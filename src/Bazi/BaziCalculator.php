<?php

declare(strict_types=1);

namespace App\Shared\Bazi;

use App\Shared\Calendar\GanZhi;
use App\Shared\Calendar\LunarConverter;
use App\Shared\Calendar\SolarTermProvider;
use App\Shared\Wuxing\WuXing;

/**
 * 八字排盘。
 *
 * 输入「公历生日 + 出生时刻」，输出四柱、五行分布、日主强弱与喜用神。
 *
 * 这是平台级能力，不属于起名：起名用它挑喜用神，命理模块用它做流年大运，
 * 解梦若按日柱起卦也要用。所以它放在 Shared 层，只依赖 Shared 里的
 * 干支表、节气表、农历换算，不反向依赖任何业务模块。
 *
 * 「名字与喜用神契不契合」这种评分属于起名业务，不在这里，
 * 见 Ceping\Module\Naming\Service\BaziFit。
 *
 * 三条必须说清楚的边界：
 *
 * ① 年柱以立春为界，不是以春节为界。农历库的 ganzhi_year 按春节算，
 *    所以年柱、月柱这里自己推，不取库的现成值。
 *
 * ② 月柱按十二「节」分界（立春、惊蛰、清明…），不是按农历月。
 *    节气数据只精确到日，因此生于交节当天时，年柱或月柱可能与实际差一柱。
 *    这种情况会在 notes 里标注，不假装准确。
 *
 * ③ 喜用神用扶抑法（日主强弱）叠加调候（寒暖燥湿），属最常见的一派做法。
 *    命理流派众多，换一派结论会不同，所以输出里必须写明所用方法，
 *    不能让用户以为这是唯一答案。
 */
final class BaziCalculator
{
    public const VERSION = 'bazi-1.2.0';

    /** 1900-01-01 的儒略日序数，与日历库同一基准 */
    private const JDN_1900_01_01 = 2415021;

    /** 1900-01-01 为甲戌日，六十甲子序号 10 */
    private const DAY_SEQ_AT_EPOCH = 10;

    public function __construct(
        private readonly SolarTermProvider $terms,
        private readonly LunarConverter $lunar,
    ) {
    }

    /**
     * @param string      $solarDate 公历生日 YYYY-MM-DD
     * @param string|null $time      出生时刻 HH:MM；null 表示「不知道」
     *
     * @return array<string, mixed>
     */
    public function calc(string $solarDate, ?string $time = null): array
    {
        $dt = $this->parseDate($solarDate);
        $year = (int) $dt->format('Y');
        $month = (int) $dt->format('n');
        $day = (int) $dt->format('j');

        if ($year < 1900 || $year > 2100) {
            throw new \InvalidArgumentException('出生年份需在 1900–2100 之间');
        }

        $notes = [];

        // ── 年柱：立春为界 ─────────────────────────────
        $liChunDay = $this->terms->dayOf($year, 3);
        $beforeLiChun = (2 === $month && null !== $liChunDay && $day < $liChunDay) || 1 === $month;
        $ganzhiYear = $beforeLiChun ? $year - 1 : $year;
        $yearGanIndex = GanZhi::mod($ganzhiYear - 4, 10);
        $yearZhiIndex = GanZhi::mod($ganzhiYear - 4, 12);

        if (2 === $month && $day === $liChunDay) {
            $notes[] = '生于立春当天，年柱以交节时刻为界，本系统按已交节计，可能与实际相差一柱';
        }

        // ── 月柱：按节气分界 ───────────────────────────
        [$monthZhiIndex, $jieName] = $this->resolveMonthZhi($year, $month, $day, $notes);
        $monthGanIndex = GanZhi::monthGanIndex($yearGanIndex, $monthZhiIndex);

        // ── 日柱：儒略日序数 ───────────────────────────
        $daySeq = $this->daySeq($year, $month, $day);

        // 晚子时（23:00 起）归次日，属子平通行处理
        $hour = null;
        if (null !== $time && '' !== $time) {
            $hour = $this->parseHour($time);
            if ($hour >= 23) {
                $daySeq = GanZhi::mod($daySeq + 1, 60);
                $notes[] = '生于 23 点后，日柱已按次日计（夜子时）';
            }
        }

        $dayGanIndex = $daySeq % 10;
        $dayZhiIndex = $daySeq % 12;

        // ── 时柱 ──────────────────────────────────────
        $hourZhiIndex = null;
        $hourGanIndex = null;
        if (null !== $hour) {
            $hourZhiIndex = GanZhi::hourZhiIndexOfTime($hour);
            $hourGanIndex = GanZhi::hourGanIndex($dayGanIndex, $hourZhiIndex);
        } else {
            $notes[] = '未填写出生时刻，时柱缺省，五行统计少一柱，喜用神判定精度受限';
        }

        $pillars = [
            'year' => $this->pillar($yearGanIndex, $yearZhiIndex, null),
            'month' => $this->pillar($monthGanIndex, $monthZhiIndex, $jieName),
            'day' => $this->pillar($dayGanIndex, $dayZhiIndex, null),
            'hour' => null !== $hourGanIndex ? $this->pillar($hourGanIndex, $hourZhiIndex, null) : null,
        ];

        // ── 五行统计（含藏干，月令加权）─────────────────
        $wuxing = $this->tallyWuxing($pillars, $monthZhiIndex);
        $total = array_sum($wuxing);
        $missing = WuXing::missing($wuxing);

        $dayMasterWuxing = GanZhi::GAN_WUXING[$dayGanIndex];
        $strength = $this->strength($wuxing, $dayMasterWuxing, $total);
        [$favorable, $unfavorable, $method] = $this->favorable($wuxing, $dayMasterWuxing, $strength, $monthZhiIndex);

        // ── 农历（仅展示，不参与排盘）───────────────────
        $lunar = null;
        $lunarDate = $this->lunar->solarToLunar($dt, $hour);
        if (null !== $lunarDate) {
            $lunar = $lunarDate->toArray();
            // 兼容旧字段名，前端与缓存里已有 isLeapMonth，一并给到
            $lunar['isLeapMonth'] = $lunarDate->isLeap;
        } else {
            $notes[] = '农历换算失败，仅按节气排盘';
        }

        return [
            'solar' => [
                'date' => $dt->format('Y-m-d'),
                'time' => null !== $hour ? sprintf('%02d:00', $hour) : null,
            ],
            'lunar' => $lunar,
            'pillars' => $pillars,
            'dayMaster' => [
                'gan' => GanZhi::GAN[$dayGanIndex],
                'wuxing' => $dayMasterWuxing,
                'strength' => $strength['label'],
                'supportRatio' => $strength['ratio'],
            ],
            'wuxing' => $wuxing,
            'wuxingPercent' => WuXing::percent($wuxing),
            'missing' => $missing,
            'favorable' => $favorable,
            'unfavorable' => $unfavorable,
            'season' => $this->seasonText($monthZhiIndex),
            'method' => $method,
            'hasHour' => null !== $hour,
            'notes' => $notes,
            'version' => self::VERSION,
        ];
    }

    /**
     * 四柱速记串：「丙午 己亥 丙申 癸巳」。时柱缺失时只给三柱。
     *
     * @param array<string, mixed> $chart calc() 的返回值
     */
    public static function pillarsText(array $chart): string
    {
        $parts = [];

        foreach (['year', 'month', 'day', 'hour'] as $key) {
            $p = $chart['pillars'][$key] ?? null;
            if (\is_array($p) && isset($p['ganzhi'])) {
                $parts[] = (string) $p['ganzhi'];
            }
        }

        return implode(' ', $parts);
    }

    // ───────────────────────── 内部 ─────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function pillar(int $ganIndex, int $zhiIndex, ?string $jie): array
    {
        return [
            'gan' => GanZhi::GAN[$ganIndex],
            'zhi' => GanZhi::ZHI[$zhiIndex],
            'ganzhi' => GanZhi::GAN[$ganIndex].GanZhi::ZHI[$zhiIndex],
            'ganWuxing' => GanZhi::GAN_WUXING[$ganIndex],
            'zhiWuxing' => GanZhi::ZHI_WUXING[$zhiIndex],
            'jie' => $jie,
        ];
    }

    /**
     * 判断出生日属于哪个「节」之后的月支。
     *
     * @param list<string> $notes
     *
     * @return array{0: int, 1: string} [月支索引, 所属节气名]
     */
    private function resolveMonthZhi(int $year, int $month, int $day, array &$notes): array
    {
        // 从后往前推：先看是否已过大雪（12 月），再立冬、寒露…
        // 顺序必须与月份一致，倒序查找才有意义。
        for ($i = 11; $i >= 0; --$i) {
            $termNo = SolarTermProvider::JIE_NO[$i];
            $termMonth = SolarTermProvider::monthOf($termNo);
            $termDay = $this->terms->dayOf($year, $termNo);

            if (null === $termDay) {
                continue;
            }

            $reached = ($month > $termMonth) || ($month === $termMonth && $day >= $termDay);
            if ($reached) {
                if ($month === $termMonth && $day === $termDay) {
                    $notes[] = sprintf(
                        '生于%s当天，月柱以交节时刻为界，本系统按已交节计',
                        $this->terms->nameOf($termNo),
                    );
                }

                return [SolarTermProvider::JIE_ZHI[$i], $this->terms->nameOf($termNo)];
            }
        }

        // 未到小寒（1 月 5 日左右）→ 仍属上一年大雪后的子月
        return [0, '大雪'];
    }

    /**
     * 日柱序号（0 = 甲子，59 = 癸亥）。
     *
     * 用儒略日序数算，不用 DateTime::diff()：后者在中国夏令时年份
     * （1986–1991 等）会因某天只有 23 小时而少算一天，日柱整列偏移。
     */
    private function daySeq(int $year, int $month, int $day): int
    {
        $a = intdiv(14 - $month, 12);
        $y = $year + 4800 - $a;
        $m = $month + 12 * $a - 3;
        $jdn = $day
            + intdiv(153 * $m + 2, 5)
            + 365 * $y
            + intdiv($y, 4)
            - intdiv($y, 100)
            + intdiv($y, 400)
            - 32045;

        return GanZhi::mod($jdn - self::JDN_1900_01_01 + self::DAY_SEQ_AT_EPOCH, 60);
    }

    /**
     * @param array<string, array<string, mixed>|null> $pillars
     *
     * @return array<string, float>
     */
    private function tallyWuxing(array $pillars, int $monthZhiIndex): array
    {
        $out = array_fill_keys(WuXing::ALL, 0.0);

        foreach ($pillars as $key => $p) {
            if (null === $p) {
                continue;
            }

            // 天干本气
            $out[$p['ganWuxing']] += 1.0;

            // 地支藏干，月令额外加权
            $cang = GanZhi::cangGan((string) $p['zhi']);
            if ([] === $cang) {
                continue;
            }

            $weights = GanZhi::CANG_WEIGHT[\count($cang)];
            $factor = ('month' === $key) ? 1.5 : 1.0;

            foreach ($cang as $i => $gan) {
                $w = GanZhi::wuxingOfGan($gan);
                if (null === $w) {
                    continue;
                }
                $out[$w] += $weights[$i] * $factor;
            }
        }

        return array_map(static fn (float $v): float => round($v, 2), $out);
    }

    /**
     * 日主强弱：生扶（印 + 比劫）占总量的比例。
     *
     * @param array<string, float> $wuxing
     *
     * @return array{label: string, ratio: float}
     */
    private function strength(array $wuxing, string $self, float $total): array
    {
        $shengMe = WuXing::generatedBy($self);
        $support = $wuxing[$self] + (null !== $shengMe ? $wuxing[$shengMe] : 0.0);
        $ratio = $total > 0 ? $support / $total : 0.5;

        $label = match (true) {
            $ratio >= 0.55 => '偏强',
            $ratio <= 0.45 => '偏弱',
            default => '中和',
        };

        return ['label' => $label, 'ratio' => round($ratio * 100, 1)];
    }

    /**
     * 喜用神：扶抑法为主，叠加调候。
     *
     * @param array<string, float> $wuxing
     * @param array{label: string, ratio: float} $strength
     *
     * @return array{0: list<string>, 1: list<string>, 2: string}
     */
    private function favorable(array $wuxing, string $self, array $strength, int $monthZhiIndex): array
    {
        $yin = WuXing::generatedBy($self);   // 印：生我
        $shiShang = WuXing::generates($self); // 食伤：我生
        $cai = WuXing::controls($self);       // 财：我克
        $guanSha = WuXing::controlledBy($self); // 官杀：克我

        $favorable = [];
        $unfavorable = [];

        if ('偏弱' === $strength['label']) {
            // 身弱宜扶：印生身、比劫帮身
            $favorable = array_values(array_filter([$yin, $self]));
            $unfavorable = array_values(array_filter([$guanSha, $shiShang, $cai]));
        } elseif ('偏强' === $strength['label']) {
            // 身强宜泄：食伤泄秀、财耗、官杀制身
            $favorable = array_values(array_filter([$guanSha, $shiShang, $cai]));
            $unfavorable = array_values(array_filter([$yin, $self]));
        } else {
            // 中和：补最弱的那项，忌最旺的那项
            $sorted = $wuxing;
            asort($sorted);
            $favorable = [(string) array_key_first($sorted)];
            arsort($sorted);
            $unfavorable = [(string) array_key_first($sorted)];
        }

        // 调候：冬月生喜火暖局，夏月生喜水润燥。
        // 只在喜用还没包含时补进去，避免和扶抑结论打架。
        $season = $this->seasonText($monthZhiIndex);
        if (str_contains($season, '冬') && !\in_array('火', $favorable, true)) {
            $favorable[] = '火';
        }
        if (str_contains($season, '夏') && !\in_array('水', $favorable, true)) {
            $favorable[] = '水';
        }

        $favorable = array_values(array_unique(array_slice($favorable, 0, 3)));
        $unfavorable = array_values(array_diff(array_unique($unfavorable), $favorable));

        $method = sprintf(
            '扶抑法：日主%s%s，%s。调候：%s',
            $self,
            $strength['label'],
            match ($strength['label']) {
                '偏弱' => '宜印比生扶',
                '偏强' => '宜食伤财官泄耗',
                default => '宜补不足、损有余',
            },
            str_contains($season, '冬') ? '冬生水旺，喜火暖局'
                : (str_contains($season, '夏') ? '夏生火炎，喜水润燥' : '四时平和，以扶抑为主')
        );

        return [$favorable, $unfavorable, $method];
    }

    private function seasonText(int $monthZhiIndex): string
    {
        return match (GanZhi::ZHI[$monthZhiIndex]) {
            '寅', '卯' => '春（木旺）',
            '巳', '午' => '夏（火旺）',
            '申', '酉' => '秋（金旺）',
            '亥', '子' => '冬（水旺）',
            default => '四季土月（土旺）',
        };
    }

    private function parseDate(string $date): \DateTimeImmutable
    {
        return LunarConverter::parse($date);
    }

    /**
     * 时刻校验用白名单正则，不用 min/max 钳制：
     * 25:00 被悄悄当成 23:00，排出来的时柱是错的，而用户看不出来。
     */
    private function parseHour(string $time): int
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time)) {
            throw new \InvalidArgumentException('出生时刻格式应为 HH:MM，且须在 00:00–23:59 之间');
        }

        return (int) explode(':', $time)[0];
    }
}
