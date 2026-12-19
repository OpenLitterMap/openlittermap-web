<?php

declare(strict_types=1);

namespace App\Services\Tags;

use App\Enums\XpScore;

final class XpCalculator
{
    /**
     * Extra tag quantities are already weighted during summary generation.
     *
     * @param array{brands: array<int, int>, materials: array<int, int>, custom_tags: array<int, int>} $tags
     */
    public static function calculateFromTags(array $tags): int
    {
        return array_sum($tags['brands']) * XpScore::Brand->xp()
            + array_sum($tags['materials']) * XpScore::Material->xp()
            + array_sum($tags['custom_tags']) * XpScore::CustomTag->xp();
    }
}
