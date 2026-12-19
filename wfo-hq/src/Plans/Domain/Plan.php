<?php

namespace WfoHq\Plans\Domain;

use WfoHq\Platform\Errors\DomainError;

final class Plan
{
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly string $nameAr,
        public readonly string $nameEn,
        public readonly bool $isPublic,
        public readonly int $sort,
    ) {
    }

    /** @return array{name_ar: string, name_en: string, is_public: bool, sort: int} validated details */
    public static function details(string $nameAr, string $nameEn, bool $isPublic, int $sort): array
    {
        foreach (['Arabic name' => $nameAr, 'English name' => $nameEn] as $label => $name) {
            $length = mb_strlen(trim($name));
            if ($length < 1 || $length > 100) {
                throw new DomainError('plan.name_invalid', "The plan's {$label} is 1 to 100 characters.");
            }
        }
        return ['name_ar' => trim($nameAr), 'name_en' => trim($nameEn), 'is_public' => $isPublic, 'sort' => max(-9999, min(9999, $sort))];
    }
}
