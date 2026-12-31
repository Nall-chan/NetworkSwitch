<?php

declare(strict_types=1);

/**
 * Namen der Port-Variablen nach den Einstellungen im Formular.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 */

namespace NetworkSwitch;

/**
 * Setzt den Namen einer Port-Variable zusammen: Präfix, Nummer, Portname, Typ, Suffix.
 * Mit den Standardwerten entstehen „Kamera“ (Schalter „Port aktiv“), „Kamera PoE“ und „Kamera Verbindung“,
 * bei einem Port ohne Namen „Port 7“, „Port 7 PoE“ und „Port 7 Verbindung“.
 */
class PortName
{
    /**
     * @param string $Label Übersetzte Beschriftung der Variable mit Platzhalter, z. B. „Port %s PoE“
     * @param bool $IsActive Variable ist der Schalter „Port aktiv“
     * @param string $Name Portname im Switch, leer = ohne Namen
     * @param array $Options Eigenschaft => Wert (Property::NameOptions)
     */
    public static function Build(string $Label, bool $IsActive, int $Number, string $Name, array $Options): string
    {
        $Prefix = (string) $Options[Property::NamePrefix];
        $Type = trim(str_replace('Port %s', '', $Label));
        $Name = trim($Name);
        if ($Name === '') {
            // Endet das Präfix schon auf „Port“, genügt die Nummer. Der Typ bleibt hier immer stehen.
            $Parts = [(preg_match('/\bPort\s*$/ui', $Prefix) ? '' : 'Port ') . $Number];
            $WithType = true;
        } else {
            $Parts = $Options[Property::NameNumber] ? [(string) $Number, $Name] : [$Name];
            $WithType = (bool) $Options[Property::NameType];
        }
        if ($WithType && !($IsActive && $Options[Property::NameOmitActive])) {
            $Parts[] = $Type;
        }
        return trim($Prefix . implode(' ', $Parts) . $Options[Property::NameSuffix]);
    }
}
