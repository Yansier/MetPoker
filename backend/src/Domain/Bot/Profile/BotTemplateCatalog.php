<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Profile;

final class BotTemplateCatalog
{
    /** @return array<string, array{name: string, avatar: string, difficulty: BotDifficulty}> */
    public static function displayTemplates(): array
    {
        return [
            'slot-01' => ['name' => '琥珀', 'avatar' => '琥', 'difficulty' => BotDifficulty::Easy],
            'slot-02' => ['name' => '云杉', 'avatar' => '杉', 'difficulty' => BotDifficulty::Normal],
            'slot-03' => ['name' => '石墨', 'avatar' => '墨', 'difficulty' => BotDifficulty::Hard],
            'slot-04' => ['name' => '流萤', 'avatar' => '萤', 'difficulty' => BotDifficulty::Easy],
            'slot-05' => ['name' => '海盐', 'avatar' => '盐', 'difficulty' => BotDifficulty::Normal],
            'slot-06' => ['name' => '极光', 'avatar' => '光', 'difficulty' => BotDifficulty::Hard],
            'slot-07' => ['name' => '秋叶', 'avatar' => '叶', 'difficulty' => BotDifficulty::Easy],
            'slot-08' => ['name' => '雪松', 'avatar' => '松', 'difficulty' => BotDifficulty::Normal],
            'slot-09' => ['name' => '青岚', 'avatar' => '岚', 'difficulty' => BotDifficulty::Hard],
            'slot-10' => ['name' => '微雨', 'avatar' => '雨', 'difficulty' => BotDifficulty::Easy],
            'slot-11' => ['name' => '远帆', 'avatar' => '帆', 'difficulty' => BotDifficulty::Normal],
            'slot-12' => ['name' => '暮星', 'avatar' => '星', 'difficulty' => BotDifficulty::Hard],
        ];
    }

    /**
     * Composes private profiles from the mapping supplied by deployment.
     *
     * @param array<string, BotPersonality> $personalityBySlot
     * @return array<string, BotProfile>
     */
    public static function profiles(array $personalityBySlot): array
    {
        $templates = self::displayTemplates();
        if (count($personalityBySlot) !== count($templates)) {
            throw new \InvalidArgumentException('A personality is required for each of the twelve slots.');
        }

        $profiles = [];
        $counts = array_fill_keys(array_column(BotPersonality::cases(), 'value'), 0);
        foreach ($templates as $slot => $template) {
            $personality = $personalityBySlot[$slot] ?? null;
            if (!$personality instanceof BotPersonality) {
                throw new \InvalidArgumentException('Every known slot needs a valid bot personality.');
            }
            ++$counts[$personality->value];
            $profiles[$slot] = BotProfile::defaults($personality, $template['difficulty']);
        }
        if (min($counts) !== 2 || max($counts) !== 2) {
            throw new \InvalidArgumentException('Each bot personality must have exactly two slots.');
        }
        return $profiles;
    }
}
