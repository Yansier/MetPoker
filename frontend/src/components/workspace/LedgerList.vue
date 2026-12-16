<script setup lang="ts">
import { ledgerTypes, localTime } from '../../api/management'
import type { LedgerItem } from '../../api/management'
import { chips } from '../../utils/poker'
import { signedChips } from '../../utils/handRecords'

defineProps<{ items: LedgerItem[] }>()
const accounts = { wallet: '钱包', escrow: '托管', system: '系统' }
</script>

<template>
  <div v-if="items.length" class="record-table" tabindex="0" role="region" aria-label="筹码流水">
    <table>
      <thead><tr><th scope="col">时间与事务</th><th scope="col">类型与原因</th><th scope="col">账目变动</th></tr></thead>
      <tbody>
        <tr v-for="item in items" :key="item.id">
          <td>{{ localTime(item.created_at) }}<small>{{ item.id }}</small></td>
          <td>{{ ledgerTypes[item.type] ?? item.type }}<small v-if="item.reason">{{ item.reason }}</small></td>
          <td><ul class="entry-list">
            <li v-for="(entry, index) in item.entries" :key="index">
              {{ accounts[entry.account_kind] }} · <strong>{{ signedChips(entry.delta) }}</strong>
              <span v-if="entry.balance_after !== null"> · 余额 {{ chips(entry.balance_after) }}</span>
              <small v-if="entry.player_id || entry.room_id">{{ [entry.player_id, entry.room_id].filter(Boolean).join(' · ') }}</small>
            </li>
          </ul></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
