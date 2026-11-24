<?php

declare(strict_types=1);

namespace App\Shared\Calendar;

/**
 * 农历日期值对象。
 *
 * 为什么不直接传底层库那个大数组：那个数组同时混了农历、干支、五行、颜色、
 * 星座、星期，字段名还是字符串数字。上游模块拿它去算东西必然要 (int) 强转，
 * 强转漏一次就是「2026 年 1 月」变「2026 年 10 月」这种错。
 * 这里定死类型，只保留日期本身该有的东西。
 */
final class LunarDate
{
    public function __construct(
        public readonly int $year,
        public readonly int $month,
        public readonly int $day,
        public readonly bool $isLeap = false,
        public readonly string $monthName = '',
        public readonly string $dayName = '',
        public readonly string $ganzhiYear = '',
        public readonly string $animal = '',
    ) {
    }

    /**
     * 由农历库的 solar2lunar()/lunar2solar() 返回值构造。
     *
     * @param array<string, mixed> $row
     */
    public static function fromLibrary(array $row): self
    {
        return new self(
            year: (int) ($row['lunar_year'] ?? 0),
            month: (int) ($row['lunar_month'] ?? 0),
            day: (int) ($row['lunar_day'] ?? 0),
            isLeap: (bool) ($row['is_leap'] ?? false),
            monthName: (string) ($row['lunar_month_chinese'] ?? ''),
            dayName: (string) ($row['lunar_day_chinese'] ?? ''),
            // 库的 ganzhi_year 按春节换年，不是立春。这里只用于展示「农历丙午年」，
            // 四柱年柱请用 BaziCalculator，两者在春节与立春之间会不同。
            ganzhiYear: (string) ($row['ganzhi_year'] ?? ''),
            animal: (string) ($row['animal'] ?? ''),
        );
    }

    /** 「丙午年十月初十」，闰月写成「闰四月」 */
    public function __toString(): string
    {
        $leap = $this->isLeap ? '闰' : '';
        $year = '' !== $this->ganzhiYear ? $this->ganzhiYear.'年' : $this->year.'年';

        return $year.$leap.$this->monthName.$this->dayName;
    }

    /**
     * @return array{year: int, month: int, day: int, isLeap: bool, monthName: string, dayName: string, ganzhiYear: string, animal: string, text: string}
     */
    public function toArray(): array
    {
        return [
            'year' => $this->year,
            'month' => $this->month,
            'day' => $this->day,
            'isLeap' => $this->isLeap,
            'monthName' => $this->monthName,
            'dayName' => $this->dayName,
            'ganzhiYear' => $this->ganzhiYear,
            'animal' => $this->animal,
            'text' => (string) $this,
        ];
    }
}
