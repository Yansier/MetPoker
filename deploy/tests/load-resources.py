"""Sample the isolated Linux load processes at two-second intervals."""

import json
import os
from pathlib import Path
import shutil
import sys
import time


PROC = Path('/proc')
CLOCK_TICKS = os.sysconf('SC_CLK_TCK')
PAGE_KIB = os.sysconf('SC_PAGE_SIZE') // 1024


def process(pid):
    try:
        fields = (PROC / str(pid) / 'stat').read_text().rsplit(')', 1)[1].split()
        return sum(int(fields[index]) for index in (11, 12, 13, 14)), int(fields[21]) * PAGE_KIB
    except (FileNotFoundError, ProcessLookupError):
        return None


def group(pid):
    root = process(pid)
    if root is None:
        return None
    try:
        descendants = (PROC / str(pid) / 'task' / str(pid) / 'children').read_text().split()
    except (FileNotFoundError, ProcessLookupError):
        return None
    children = [sample for child in descendants if (sample := process(int(child))) is not None]
    return tuple(sum(metric) for metric in zip(root, *children))


def measure(directory, database, fpm, nginx, gateway):
    output = directory / 'load-resources.json'
    draft = output.with_suffix('.tmp')
    pid_path = Path(str(database) + '.realtime.pid')
    pids = {'fpm': fpm, 'nginx': nginx, 'gateway': gateway}
    first, previous = {}, {}
    evidence = {'sampling_seconds': 2, 'logical_cpus': len(os.sched_getaffinity(0)),
                'process_groups': {}, 'sqlite_peak_allocated_kib': 0,
                'disk_free_at_start_bytes': shutil.disk_usage(directory).free}
    evidence['disk_free_min_bytes'] = evidence['disk_free_at_start_bytes']

    while process(fpm) and process(nginx) and process(gateway):
        if 'authority' not in pids and pid_path.is_file():
            pids['authority'] = int(pid_path.read_text().strip())
        now = time.monotonic()
        for label, pid in pids.items():
            sample = group(pid)
            if sample is None:
                continue
            ticks, rss = sample
            record = evidence['process_groups'].setdefault(label, {'peak_rss_kib': 0, 'peak_cpu_pct_of_one_core': 0})
            started, initial_ticks = first.setdefault(label, (now, ticks))
            last_time, last_ticks = previous.get(label, (now, ticks))
            previous[label] = (now, ticks)
            cpu_total = max(0, ticks - initial_ticks) / CLOCK_TICKS
            record['cpu_seconds'] = round(cpu_total, 3)
            record['elapsed_seconds'] = round(now - started, 3)
            if now > last_time:
                cpu_pct = max(0, ticks - last_ticks) / CLOCK_TICKS / (now - last_time) * 100
                record['peak_cpu_pct_of_one_core'] = max(record['peak_cpu_pct_of_one_core'], round(cpu_pct, 2))
            record['peak_rss_kib'] = max(record['peak_rss_kib'], rss)
        disk_kib = 0
        for suffix in ('', '-wal', '-shm', '.realtime.log'):
            try:
                disk_kib += Path(str(database) + suffix).stat().st_blocks // 2
            except FileNotFoundError:
                continue
        evidence['sqlite_peak_allocated_kib'] = max(evidence['sqlite_peak_allocated_kib'], disk_kib)
        evidence['disk_free_min_bytes'] = min(evidence['disk_free_min_bytes'], shutil.disk_usage(directory).free)
        draft.write_text(json.dumps(evidence), encoding='utf-8')
        draft.replace(output)
        time.sleep(2)


if __name__ == '__main__':
    measure(Path(sys.argv[1]), Path(sys.argv[2]), int(sys.argv[3]), int(sys.argv[4]), int(sys.argv[5]))
