<?php

declare(strict_types=1);

namespace App\Shared\Calendar;

use Overtrue\ChineseCalendar\Calendar;

/**
 * 公历 ↔ 农历换算。
 *
 * 全平台唯一的农历入口。起名要用（农历生日展示）、命理要用（排盘、流年）、
 * 解梦要用（按农历日期查吉凶），所以它不属于任何一个业务模块。
 *
 * 三个约定：
 *   ① 失败返回 null，不抛异常。日期合法性该由调用方在入参层校验，
 *      这里再抛一层只会让上层写一堆 try/catch 去猜错误含义。
 *   ② 传了 23 点，农历日期进次日（子时为一日之始）。这是农历本身的规则，
 *      不是 bug；八字日柱也遵循同一规则，两处行为必须一致。
 *   ③ 农历年按春节换年。八字年柱按立春换年，二者在春节到立春之间不同，
 *      需要四柱请用 App\Shared\Bazi\BaziCalculator，不要拿这里的字段凑。
 */
final class LunarConverter
{
    private const WEEKDAY = ['一', '二', '三', '四', '五', '六', '日'];

    private Calendar $calendar;

    public function __construct(private readonly SolarTermProvider $terms)
    {
        $this->calendar = new Calendar();
    }

    /**
     * 公历转农历。
     *
     * @param string|\DateTimeInterface $date 公历日期，字符串须为 YYYY-MM-DD
     * @param int|null                  $hour 出生小时 0–23；23 点会影响日期归属
     */
    public function solarToLunar(string|\DateTimeInterface $date, ?int $hour = null): ?LunarDate
    {
        try {
            [$y, $m, $d] = $this->parts($date);

            return LunarDate::fromLibrary($this->calendar->solar2lunar($y, $m, $d, $hour));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 农历转公历。闰月需显式指定，否则会被当成普通月。
     */
    public function lunarToSolar(int $year, int $month, int $day, bool $isLeap = false): ?\DateTimeImmutable
    {
        try {
            $row = $this->calendar->lunar($year, $month, $day, $isLeap);
            $dt = \DateTimeImmutable::createFromFormat(
                '!Y-n-j',
                sprintf('%d-%d-%d', (int) $row['gregorian_year'], (int) $row['gregorian_month'], (int) $row['gregorian_day']),
            );

            return false === $dt ? null : $dt;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 一个日期在平台上通常要同时用到的东西，一次给全，避免上层重复解析。
     *
     * @return array{
     *     solar: array{date: string, weekday: string, constellation: string},
     *     lunar: array<string, mixed>|null,
     *     solarTerm: string|null
     * }|null
     */
    public function context(string|\DateTimeInterface $date, ?int $hour = null): ?array
    {
        try {
            [$y, $m, $d] = $this->parts($date);
        } catch (\Throwable) {
            return null;
        }

        $dt = \DateTimeImmutable::createFromFormat('!Y-n-j', sprintf('%d-%d-%d', $y, $m, $d));
        if (false === $dt) {
            return null;
        }

        $lunar = $this->solarToLunar($dt, $hour);

        return [
            'solar' => [
                'date' => $dt->format('Y-m-d'),
                'weekday' => '星期'.self::WEEKDAY[(int) $dt->format('N') - 1],
                'constellation' => $this->constellation($m, $d),
            ],
            'lunar' => $lunar?->toArray(),
            'solarTerm' => $this->terms->termOfDay($y, $m, $d),
        ];
    }

    /**
     * 星座。按公历月日算，跨月边界与常见划分一致。
     */
    public function constellation(int $month, int $day): string
    {
        $edges = [
            [1, 20, '摩羯', '水瓶'], [2, 19, '水瓶', '双鱼'], [3, 21, '双鱼', '白羊'],
            [4, 20, '白羊', '金牛'], [5, 21, '金牛', '双子'], [6, 22, '双子', '巨蟹'],
            [7, 23, '巨蟹', '狮子'], [8, 23, '狮子', '处女'], [9, 23, '处女', '天秤'],
            [10, 24, '天秤', '天蝎'], [11, 23, '天蝎', '射手'], [12, 22, '射手', '摩羯'],
        ];

        $edge = $edges[max(0, min(11, $month - 1))];

        return $day < $edge[1] ? $edge[2] : $edge[3];
    }

    /**
     * 严格解析公历日期。
     *
     * 不用 DateTimeImmutable::createFromFormat 直接判断：它会把 2026-02-30
     * 自动顺延成 3 月 2 日、把 2026-13-01 顺延成 2027 年，返回的对象看起来完全正常。
     * 所以必须再走一次 checkdate()。
     *
     * @throws \InvalidArgumentException 格式或日期不存在
     */
    public static function parse(string|\DateTimeInterface $date): \DateTimeImmutable
    {
        if ($date instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromFormat('!Y-m-d', $date->format('Y-m-d')) ?: throw new \InvalidArgumentException('日期无效');
        }

        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $date, $m)) {
            throw new \InvalidArgumentException('日期格式应为 YYYY-MM-DD');
        }

        [, $y, $mo, $d] = array_map('intval', $m);

        if (!checkdate($mo, $d, $y)) {
            throw new \InvalidArgumentException('日期不存在');
        }

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mo, $d));
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function parts(string|\DateTimeInterface $date): array
    {
        $dt = self::parse($date);

        return [(int) $dt->format('Y'), (int) $dt->format('n'), (int) $dt->format('j')];
    }
}
