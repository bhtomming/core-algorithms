<?php

declare(strict_types=1);

namespace App\Shared\Wuxing;

/**
 * 五行生克。
 *
 * 起名要判断「字属什么、喜用什么」，命理要判断「日主强弱、财官印食」，
 * 解梦也可能按五行归类。生克关系只该有一份定义。
 *
 * 注意这里说的是「五行之间」的关系，不涉及具体某个字怎么取五行——
 * 字库的五行归属是业务数据，由各模块自己的字库决定。
 */
final class WuXing
{
    public const ALL = ['木', '火', '土', '金', '水'];

    /** 相生：key 生 value */
    public const SHENG = ['木' => '火', '火' => '土', '土' => '金', '金' => '水', '水' => '木'];

    /** 相克：key 克 value */
    public const KE = ['木' => '土', '土' => '水', '水' => '火', '火' => '金', '金' => '木'];

    public static function isKnown(string $wuxing): bool
    {
        return \in_array($wuxing, self::ALL, true);
    }

    /** 我生者（食伤） */
    public static function generates(string $wuxing): ?string
    {
        return self::SHENG[$wuxing] ?? null;
    }

    /** 生我者（印） */
    public static function generatedBy(string $wuxing): ?string
    {
        $i = array_search($wuxing, self::SHENG, true);

        return false === $i ? null : (string) $i;
    }

    /** 我克者（财） */
    public static function controls(string $wuxing): ?string
    {
        return self::KE[$wuxing] ?? null;
    }

    /** 克我者（官杀） */
    public static function controlledBy(string $wuxing): ?string
    {
        $i = array_search($wuxing, self::KE, true);

        return false === $i ? null : (string) $i;
    }

    /**
     * 以 $self 为我，判断 $other 与我的关系。
     *
     * @return '同我'|'我生'|'我克'|'生我'|'克我'|'未知'
     */
    public static function relation(string $self, string $other): string
    {
        if (!self::isKnown($self) || !self::isKnown($other)) {
            return '未知';
        }

        return match (true) {
            $self === $other => '同我',
            self::SHENG[$self] === $other => '我生',
            self::KE[$self] === $other => '我克',
            self::SHENG[$other] === $self => '生我',
            self::KE[$other] === $self => '克我',
            default => '未知',
        };
    }

    /**
     * 统计结果里近乎为零的五行，视为「缺」。
     *
     * 阈值不设成 0：藏干加权后常有 0.1 的残值，那是取了余气，不算缺。
     *
     * @param array<string, float> $counts
     *
     * @return list<string>
     */
    public static function missing(array $counts, float $threshold = 0.15): array
    {
        $out = [];

        foreach (self::ALL as $w) {
            if (($counts[$w] ?? 0.0) < $threshold) {
                $out[] = $w;
            }
        }

        return $out;
    }

    /**
     * 占比，四舍五入到整数百分比，保证五项加起来不超过 100 的观感问题
     * 由前端处理，这里只做算术。
     *
     * @param array<string, float> $counts
     *
     * @return array<string, int>
     */
    public static function percent(array $counts): array
    {
        $total = array_sum($counts);
        $out = [];

        foreach (self::ALL as $w) {
            $out[$w] = $total > 0 ? (int) round(($counts[$w] ?? 0.0) / $total * 100) : 0;
        }

        return $out;
    }
}
