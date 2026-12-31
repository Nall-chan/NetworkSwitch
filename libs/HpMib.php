<?php

declare(strict_types=1);

/**
 * Zusatzwerte für Switches von HP/Aruba (Herstellerzweig 1.3.6.1.4.1.11), nur mit eingeschalteter Option und nur lesend.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 */

namespace NetworkSwitch\Device;

require_once __DIR__ . '/VendorMib.php';

/**
 * CPU-Last, Lüfter und PoE-Leistung je Port. Im selben Zweig liegen schreibbare Objekte, die hier nie vorkommen.
 */
class HpMib extends VendorMib
{
    /** Zweig des Herstellers, auch Anfang von sysObjectID */
    public const Enterprise = '1.3.6.1.4.1.11.';

    /** hpSwitchCpuStat (STATISTICS-MIB) ohne den Index .0: CPU-Last in % */
    public const HpSwitchCpuStat = '1.3.6.1.4.1.11.2.14.11.5.1.9.6.1';

    /** hpicfFanState (FAN-MIB), Index = Lüfter, Werte wie FanState */
    public const HpicfFanState = '1.3.6.1.4.1.11.2.14.11.5.1.54.2.1.1.4';

    /** hpicfPoePethPsePortActualPower (HP-ICF-POE-MIB), Index wie RFC 3621, in mW */
    public const HpicfPoePethPsePortActualPower = '1.3.6.1.4.1.11.2.14.11.1.9.1.1.1.8';

    public static function Name(): string
    {
        return 'HP/Aruba';
    }

    public static function Supports(string $ObjectID): bool
    {
        return str_starts_with($ObjectID, self::Enterprise);
    }

    public static function TestColumns(): array
    {
        return [self::HpSwitchCpuStat, self::HpicfFanState, self::HpicfPoePethPsePortActualPower];
    }

    public static function Extend(array $State, \Closure $Walk): array
    {
        $State = self::AddCpu($State, $Walk('HP CPU', [self::HpSwitchCpuStat])[self::HpSwitchCpuStat] ?? []);
        $State = self::AddFans($State, $Walk('HP fans', [self::HpicfFanState])[self::HpicfFanState] ?? []);
        return self::AddPoePower($State, $Walk('HP PoE power', [self::HpicfPoePethPsePortActualPower])[self::HpicfPoePethPsePortActualPower] ?? []);
    }
}
