# ceping/core-algorithms

术数共用算法包：农历换算、干支、二十四节气、五行生克与八字排盘。

供 `ceping/module-naming`、`ceping/module-bazi`、`ceping/module-dream` 共同依赖，保证三个业务包拿到的是同一份历法与排盘结果——不会出现「起名算出来属火、命理算出来属水」这类口径漂移。

## 安装

平台侧用 VCS 仓库引入：

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:<用户>/core-algorithms.git" }
],
"require": {
    "ceping/core-algorithms": "^1.0"
}
```

本地调试可临时改用 path 仓库：

```json
{ "type": "path", "url": "D:/composerPackage/core-algorithms", "options": { "symlink": true } }
```

> Windows 下 Git Bash 生成的 POSIX 符号链接 PHP 解析不了，请改用 PowerShell 或 `mklink /J` 重建 junction。

## 命名空间

包内类保持 `App\Shared\*` 命名空间，与平台 `src/Shared` 现状一致，平台代码无需改动即可切换依赖来源。

## API 速查

| 类 | 主要方法 | 说明 |
|---|---|---|
| `App\Shared\Calendar\GanZhi` | 常量 `GAN` / `ZHI` / `GAN_WUXING` / `ZHI_WUXING` / `ZHI_CANG` / `ZODIAC`，`mod()` | 干支基础表，统一索引：天干 0=甲、地支 0=子、甲子 0…59 |
| `App\Shared\Calendar\LunarConverter` | `solarToLunar()` / `lunarToSolar()` / `context()` / `constellation()` | 公历↔农历，全平台唯一入口；23 点进次日，农历年按春节换年 |
| `App\Shared\Calendar\LunarDate` | 只读属性 + `toArray()` | 农历日期值对象 |
| `App\Shared\Calendar\SolarTermProvider` | `dayOf()` / `termOfDay()` / `termsOfYear()` / `jieOfMonth()` | 节气唯一来源；序号 1=小寒…24=冬至，奇数为「节」、偶数为「气」 |
| `App\Shared\Wuxing\WuXing` | 常量 `ALL` / `SHENG` / `KE` + 生克算子 | 五行生克关系，不涉及具体字的五行（那是业务字库数据） |
| `App\Shared\Bazi\BaziCalculator` | `calc(string $solarDate, ?string $time): array` | 四柱、五行分布、日主强弱、喜用忌神 |

## 边界与口径

- 年柱以**立春**为界，不是春节；月柱按十二**节**分界，不是农历月。农历库自带的 `ganzhi_year` 按春节算，不可直接取用。
- 节气数据精度只到日，生于交节当天时可能差一柱，结果里会写入 `notes` 标注，不假装准确。
- 喜用神用扶抑法叠加调候，属常见一派做法；输出会写明所用方法，避免被当成唯一答案。
- 本包只产出结构与关系，不产出吉凶结论或解释文案；评分、解释属于业务包。

## 测试

```bash
composer install
vendor/bin/phpunit
```

历法类需覆盖：闰月、立春前后、子时边界、交节当天四类回归用例。

## 发布

版本从 git tag 推导。用户创建 GitHub 仓库后执行：

```bash
git remote add origin <仓库地址>
git push -u origin main
git tag v1.0.0 && git push --tags
```
