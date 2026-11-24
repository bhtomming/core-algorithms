<?php

declare(strict_types=1);

namespace App\Shared\Calendar;

use Overtrue\ChineseCalendar\Calendar;

/**
 * 二十四节气查询。
 *
 * 全平台唯一的节气来源。命理、黄历、择日、解梦里想按节气分界的地方都走这里，
 * 不要在各自模块里再调一次 ChineseCalendar::getTerm()。
 *
 * 精度说明（必须向下游如实传递）：第三方库只给到「日」，不给交节的时刻。
 * 所以生于交节当天时，按本类判断是「已交节」（取当日 00:00 为界），
 * 而实际交节可能在当天下午。这个误差无法在本层消除，需调用方在 notes 里标注。
 *
 * 序号约定：1=小寒、2=大寒、3=立春 …… 24=冬至。
 * 奇数序号为「节」（月令分界），偶数序号为「气」（中气）。
 */
final class SolarTermProvider
{
    /**
     * 二十四节气，索引 0 对应序号 1（小寒）。
     * 「节」与「气」是交替排列的（小寒节、大寒气、立春节…），
     * 不要靠位置猜，一律用 isJie() 判断。
     */
    public const NAMES = [
        '小寒', '大寒', '立春', '雨水', '惊蛰', '春分', '清明', '谷雨',
        '立夏', '小满', '芒种', '夏至', '小暑', '大暑', '立秋', '处暑',
        '白露', '秋分', '寒露', '霜降', '立冬', '小雪', '大雪', '冬至',
    ];

    /** 十二「节」的序号，按月份顺序：1 月小寒 … 12 月大雪 */
    public const JIE_NO = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23];

    /** 十二「节」对应的月支索引：丑、寅、卯…子 */
    public const JIE_ZHI = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 0];

    /** @var array<int, array<int, int|null>> 年份 => [序号 => 日]，避免每次重复解码整年数据 */
    private array $cache = [];

    private Calendar $calendar;

    public function __construct()
    {
        $this->calendar = new Calendar();
    }

    public function nameOf(int $termNo): string
    {
        return self::NAMES[self::clampNo($termNo) - 1];
    }

    /** 奇数序号是「节」，负责分月令 */
    public static function isJie(int $termNo): bool
    {
        return $termNo >= 1 && $termNo <= 23 && 1 === $termNo % 2;
    }

    /** 节气所在公历月份：小寒/大寒在 1 月，立春/雨水在 2 月…… */
    public static function monthOf(int $termNo): int
    {
        return (int) ceil(self::clampNo($termNo) / 2);
    }

    /**
     * 某年某节气在当月的第几日。数据缺失返回 null。
     */
    public function dayOf(int $year, int $termNo): ?int
    {
        if ($termNo < 1 || $termNo > 24) {
            return null;
        }

        $day = $this->yearTerms($year)[$termNo] ?? null;

        return (null === $day || $day < 1) ? null : $day;
    }

    /**
     * @return array{month: int, day: int}|null
     */
    public function monthDayOf(int $year, int $termNo): ?array
    {
        $day = $this->dayOf($year, $termNo);

        return null === $day ? null : ['month' => self::monthOf($termNo), 'day' => $day];
    }

    /**
     * 某年二十四节气全表。给黄历、择日这类需要整年数据的场景用。
     *
     * @return list<array{no: int, name: string, month: int, day: int, isJie: bool}>
     */
    public function termsOfYear(int $year): array
    {
        $terms = [];

        foreach ($this->yearTerms($year) as $no => $day) {
            if (null === $day) {
                continue;
            }
            $terms[] = [
                'no' => $no,
                'name' => $this->nameOf($no),
                'month' => self::monthOf($no),
                'day' => $day,
                'isJie' => self::isJie($no),
            ];
        }

        return $terms;
    }

    /**
     * 某月的两个节气。
     *
     * @return list<array{no: int, name: string, month: int, day: int, isJie: bool}>
     */
    public function termsOfMonth(int $year, int $month): array
    {
        $jieNo = 2 * max(1, min(12, $month)) - 1;
        $out = [];

        foreach ([$jieNo, $jieNo + 1] as $no) {
            $day = $this->dayOf($year, $no);
            if (null === $day) {
                continue;
            }
            $out[] = [
                'no' => $no,
                'name' => $this->nameOf($no),
                'month' => self::monthOf($no),
                'day' => $day,
                'isJie' => self::isJie($no),
            ];
        }

        return $out;
    }

    /**
     * 某月的「节」（月令起点）。
     *
     * @return array{no: int, name: string, month: int, day: int}|null
     */
    public function jieOfMonth(int $year, int $month): ?array
    {
        $no = 2 * $month - 1;
        $day = $this->dayOf($year, $no);

        if (null === $day) {
            return null;
        }

        return ['no' => $no, 'name' => $this->nameOf($no), 'month' => $month, 'day' => $day];
    }

    /**
     * 当天是否节气日，是则返回节气名。
     */
    public function termOfDay(int $year, int $month, int $day): ?string
    {
        foreach ($this->termsOfMonth($year, $month) as $t) {
            if ($t['day'] === $day) {
                return $t['name'];
            }
        }

        return null;
    }

    /**
     * 整年 24 个节气的日号。顺序一次算完并缓存：
     * 底层的 getTerm() 每次都要把全年十六进制串拆成 6 组再取子串，
     * 批量排盘时逐条调用会产生可观的重复开销。
     *
     * @return array<int, int|null>
     */
    private function yearTerms(int $year): array
    {
        if (isset($this->cache[$year])) {
            return $this->cache[$year];
        }

        $out = [];

        if ($year < 1900 || $year > 2100) {
            return $this->cache[$year] = $out;
        }

        for ($no = 1; $no <= 24; ++$no) {
            // 库返回的是 substr 出来的字符串，必须强转。
            // 曾因判断 is_int() 把全部有效值当成缺失，月柱整列退化成子月。
            $d = (int) $this->calendar->getTerm($year, $no);
            $out[$no] = $d > 0 ? $d : null;
        }

        return $this->cache[$year] = $out;
    }

    private static function clampNo(int $termNo): int
    {
        return max(1, min(24, $termNo));
    }
}
