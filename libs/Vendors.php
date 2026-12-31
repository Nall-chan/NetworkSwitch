<?php

declare(strict_types=1);

/**
 * Hersteller, für die das Modul Zusatzwerte kennt.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 */

namespace NetworkSwitch\Device;

require_once __DIR__ . '/SwitchReader.php';
require_once __DIR__ . '/HpMib.php';
require_once __DIR__ . '/ArubaCxMib.php';
require_once __DIR__ . '/CiscoMib.php';
require_once __DIR__ . '/MikroTikMib.php';

/**
 * Liste der Hersteller und Erkennung anhand von sysObjectID. Ein neuer Hersteller braucht nur eine Klasse und einen Eintrag hier.
 */
class Vendors
{
    /** @var class-string<VendorValues>[] */
    public const All = [HpMib::class, ArubaCxMib::class, CiscoMib::class, MikroTikMib::class];

    /**
     * Hersteller zu einer sysObjectID.
     *
     * @return class-string<VendorValues>|null null, wenn das Modul für das Gerät keine Zusatzwerte kennt
     */
    public static function Find(string $ObjectID): ?string
    {
        foreach (self::All as $Vendor) {
            if ($Vendor::Supports($ObjectID)) {
                return $Vendor;
            }
        }
        return null;
    }
}
