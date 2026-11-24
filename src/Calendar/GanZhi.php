<?php

declare(strict_types=1);

namespace App\Shared\Calendar;

/**
 * 干支基础表与换算。
 *
 * 纯静态、无状态、无依赖——整个平台所有涉及干支的地方都从这里取，
 * 不允许各模块自己再抄一份天干地支表。抄一份就会有一份抄错：
 * 藏干顺序错一位、五行映射错一行，排出来的盘全是错的，但表面上完全正常。
 *
 * 索引约定（全平台统一）：
 *   天干 0=甲 … 9=癸
 *   地支 0=子 … 11=亥
 *   六十甲子 0=甲子 … 59=癸亥
 */
final class GanZhi
{
    public const GAN = ['甲', '乙', '丙', '丁', '戊', '己', '庚', '辛', '壬', '癸'];

    public const ZHI = ['子', '丑', '寅', '卯', '辰', '巳', '午', '未', '申', '酉', '戌', '亥'];

    /** 天干五行，索引与 self::GAN 对齐 */
    public const GAN_WUXING = ['木', '木', '火', '火', '土', '土', '金', '金', '水', '水'];

    /** 地支五行（本气），索引与 self::ZHI 对齐 */
    public const ZHI_WUXING = ['水', '土', '木', '木', '土', '火', '火', '土', '金', '金', '土', '水'];

    /**
     * 地支藏干，顺序为「本气、中气、余气」，索引与 self::ZHI 对齐。
     *
     * 这张表是全平台最容易抄错的一处：午藏「丁己」而不是「丁己乙」，
     * 亥藏「壬甲」而不是「壬甲戊」。改动前请对照《渊海子平》。
     */
    public const ZHI_CANG = [
        ['癸'],                 // 子
        ['己', '癸', '辛'],     // 丑
        ['甲', '丙', '戊'],     // 寅
        ['乙'],                 // 卯
        ['戊', '乙', '癸'],     // 辰
        ['丙', '戊', '庚'],     // 巳
        ['丁', '己'],           // 午
        ['己', '丁', '乙'],     // 未
        ['庚', '壬', '戊'],     // 申
        ['辛'],                 // 酉
        ['戊', '辛', '丁'],     // 戌
        ['壬', '甲'],           // 亥
    ];

    /** 藏干权重，按藏干个数分配 */
    public const CANG_WEIGHT = [
        1 => [1.0],
        2 => [0.7, 0.3],
        3 => [0.6, 0.25, 0.15],
    ];

    /** 生肖，索引与 self::ZHI 对齐 */
    public const ZODIAC = ['鼠', '牛', '虎', '兔', '龙', '蛇', '马', '羊', '猴', '鸡', '狗', '猪'];

    public static function gan(int $index): string
    {
        return self::GAN[self::mod($index, 10)];
    }

    public static function zhi(int $index): string
    {
        return self::ZHI[self::mod($index, 12)];
    }

    /**
     * 六十甲子序号 → 干支字符串。
     */
    public static function ganzhi(int $seq60): string
    {
        $seq60 = self::mod($seq60, 60);

        return self::GAN[$seq60 % 10].self::ZHI[$seq60 % 12];
    }

    /**
     * 干支字符串 → 六十甲子序号。非法输入返回 null，不抛异常。
     */
    public static function seqOf(string $ganzhi): ?int
    {
        if (2 !== mb_strlen($ganzhi)) {
            return null;
        }

        $g = array_search(mb_substr($ganzhi, 0, 1), self::GAN, true);
        $z = array_search(mb_substr($ganzhi, 1, 1), self::ZHI, true);

        if (false === $g || false === $z) {
            return null;
        }

        // 干支必须同奇同偶，否则是无解组合（如「甲丑」）
        if ($g % 2 !== $z % 2) {
            return null;
        }

        for ($i = 0; $i < 60; ++$i) {
            if ($i % 10 === $g && $i % 12 === $z) {
                return $i;
            }
        }

        return null;
    }

    public static function ganIndexOf(string $gan): ?int
    {
        $i = array_search($gan, self::GAN, true);

        return false === $i ? null : $i;
    }

    public static function zhiIndexOf(string $zhi): ?int
    {
        $i = array_search($zhi, self::ZHI, true);

        return false === $i ? null : $i;
    }

    public static function wuxingOfGan(string $gan): ?string
    {
        $i = self::ganIndexOf($gan);

        return null === $i ? null : self::GAN_WUXING[$i];
    }

    public static function wuxingOfZhi(string $zhi): ?string
    {
        $i = self::zhiIndexOf($zhi);

        return null === $i ? null : self::ZHI_WUXING[$i];
    }

    /**
     * @return list<string>
     */
    public static function cangGan(string $zhi): array
    {
        $i = self::zhiIndexOf($zhi);

        return null === $i ? [] : self::ZHI_CANG[$i];
    }

    public static function zodiacOfZhi(string $zhi): ?string
    {
        $i = self::zhiIndexOf($zhi);

        return null === $i ? null : self::ZODIAC[$i];
    }

    /**
     * 五虎遁：由年干与月支推月干。
     *
     * 口诀「甲己之年丙作首」——甲/己年寅月天干为丙。
     */
    public static function monthGanIndex(int $yearGanIndex, int $monthZhiIndex): int
    {
        $yinGan = (self::mod($yearGanIndex, 5)) * 2 + 2;
        $offsetFromYin = self::mod($monthZhiIndex - 2, 12);

        return self::mod($yinGan + $offsetFromYin, 10);
    }

    /**
     * 五鼠遁：由日干与时支推时干。
     *
     * 口诀「甲己还加甲」——甲/己日子时为甲子。
     */
    public static function hourGanIndex(int $dayGanIndex, int $hourZhiIndex): int
    {
        return self::mod((self::mod($dayGanIndex, 5)) * 2 + $hourZhiIndex, 10);
    }

    /**
     * 时辰索引：23:00–00:59 为子时(0)，01:00–02:59 为丑时(1)…
     */
    public static function hourZhiIndexOfTime(int $hour): int
    {
        return (int) floor((($hour + 1) % 24) / 2);
    }

    public static function mod(int $a, int $b): int
    {
        return (($a % $b) + $b) % $b;
    }
}
