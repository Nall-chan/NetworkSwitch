<?php

declare(strict_types=1);

/**
 * Testdaten für Nutzer: Rohwerte des Switches zum Prüfen und Ergänzen des Moduls.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 */

namespace NetworkSwitch\Device;

use NetworkSwitch\SNMP\Client;
use NetworkSwitch\SNMP\ErrorStatusException;
use NetworkSwitch\SNMP\ParseException;
use NetworkSwitch\SNMP\TimeoutException;

require_once __DIR__ . '/SNMP.php';
require_once __DIR__ . '/SwitchReader.php';

/**
 * Liest die Tabellen, die das Modul auswertet, ohne sie zu deuten, und entfernt persönliche Angaben.
 * ARP- und MAC-Tabelle bleiben außen vor. Communitys sind hier nicht bekannt.
 */
class TestData
{
    /** Tabellen nach RFC */
    private const Groups = [
        'interfaces' => [
            Mib::IfType, Mib::IfConnectorPresent, Mib::IfAdminStatus, Mib::IfOperStatus, Mib::IfHighSpeed, Mib::IfName, Mib::IfAlias,
            Mib::IfHCInOctets, Mib::IfHCOutOctets, Mib::IfInErrors, Mib::IfOutErrors, Mib::IfInDiscards, Mib::IfOutDiscards
        ],
        'bridgePorts' => [Mib::Dot1dBasePortIfIndex],
        'stack'       => [Mib::IfStackStatus],
        'duplex'      => [Mib::Dot3StatsDuplexStatus],
        'connectors'  => [Mib::IfMauType],
        'poePorts'    => [Mib::PethPsePortAdminEnable, Mib::PethPsePortDetectionStatus, Mib::PethPsePortPowerClassifications],
        'poeMain'     => [Mib::PethMainPsePower, Mib::PethMainPseConsumptionPower],
        'processors'  => [Mib::HrProcessorLoad]
    ];

    /** Übliche Namen von Schnittstellen. Alles andere kann vom Nutzer stammen. */
    private const InterfaceName = '/^(?:[a-z]|port|ether|eth|sfp|sfp-sfpplus|sfpplus|sfp28|qsfpplus|qsfp28|combo|trk|lag|vlan|lo|loopback|bridge|mgmt|po|port-channel|vl|' .
        'fa|gi|te|tw|twe|fo|hu|fastethernet|(?:tengigabit|twentyfivegige|fortygigabit|hundredgige|twogigabit|fivegigabit|gigabit)(?:ethernet)?)?[ -]?\d*(?:[\/.:-]\d+)*$/i';

    /** @var string Name des Switches, wird aus allen Texten entfernt */
    private string $SystemName = '';

    public function __construct(private Client $Client)
    {
    }

    /**
     * Rohwerte des Switches ohne persönliche Angaben. Fehler einzelner Tabellen stehen im Ergebnis.
     *
     * @param class-string<VendorValues>[] $Vendors Hersteller, deren Werte gelesen werden dürfen, leer = keine
     * @return array Gruppe => [OID der Spalte => [Index => Wert]] oder ['error' => Text]
     */
    public function Collect(array $Vendors): array
    {
        $System = $this->Client->Get([Mib::SysUpTime, Mib::SysObjectID, Mib::SysDescr, Mib::SysName, Mib::SysLocation]);
        $this->SystemName = SwitchReader::Text($System[Mib::SysName]);
        $Result = [
            'system' => [
                Mib::SysUpTime   => $System[Mib::SysUpTime],
                Mib::SysObjectID => $System[Mib::SysObjectID],
                Mib::SysDescr    => $this->Clean($System[Mib::SysDescr]),
                Mib::SysName     => self::Mask($System[Mib::SysName]),
                Mib::SysLocation => self::Mask($System[Mib::SysLocation])
            ],
            'manufacturer' => null
        ];
        $Groups = self::Groups;
        foreach ($Vendors as $Vendor) {
            if ($Vendor::Supports((string) $System[Mib::SysObjectID])) {
                $Result['manufacturer'] = $Vendor::Name();
                $Groups['manufacturerValues'] = $Vendor::TestColumns();
                break;
            }
        }
        foreach ($Groups as $Name => $Columns) {
            $Result[$Name] = $this->Read($Columns);
        }
        return $Result;
    }

    /**
     * Ist der Name einer Schnittstelle vom Hersteller vorgegeben? Eigene Namen (z. B. bei MikroTik) werden entfernt.
     */
    public static function IsInterfaceName(string $Name): bool
    {
        return preg_match(self::InterfaceName, $Name) === 1;
    }

    /**
     * Spalten einer Gruppe.
     */
    private function Read(array $Columns): array
    {
        try {
            $Result = $this->Client->Walk($Columns);
        } catch (TimeoutException $Error) {
            // Nur diese Tabelle ohne Antwort oder das ganze Gerät?
            $this->Client->Get([Mib::SysUpTime]);
            return ['error' => $Error->getMessage()];
        } catch (ErrorStatusException | ParseException $Error) {
            return ['error' => $Error->getMessage()];
        }
        foreach ($Result as $Column => $Rows) {
            foreach ($Rows as $Index => $Value) {
                if (is_string($Value)) {
                    $Result[$Column][$Index] = match (true) {
                        $Column === Mib::IfAlias                                                          => self::Mask($Value),
                        ($Column === Mib::IfName) && !self::IsInterfaceName(SwitchReader::Text($Value))   => self::Mask($Value),
                        default                                                                           => $this->Clean($Value)
                    };
                }
            }
        }
        return $Result;
    }

    /**
     * Text ohne Namen des Switches, MAC- und IPv4-Adressen. OIDs bleiben unverändert.
     */
    private function Clean(mixed $Value): string
    {
        $Text = SwitchReader::Text($Value);
        if (preg_match('/^1\.3\.6(\.\d+)+$/', $Text)) {
            return $Text;
        }
        if ($this->SystemName !== '') {
            $Text = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($this->SystemName, '/') . '(?![\p{L}\p{N}])/iu', '***', $Text);
        }
        $Text = (string) preg_replace('/\b[0-9a-f]{2}([-:])(?:[0-9a-f]{2}\1){4}[0-9a-f]{2}\b/i', '***', $Text);
        return (string) preg_replace_callback(
            '/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/',
            // Versionsnummern wie 16.02.0.10 sehen aus wie Adressen, private Adressen beginnen aber mit 10, 172 oder 192
            fn (array $Match): string => preg_match('/^(10|172|192)\./', $Match[0]) ? '***' : $Match[0],
            $Text
        );
    }

    /**
     * Ersetzt einen vom Nutzer vergebenen Text, erkennbar bleibt nur die Länge.
     */
    private static function Mask(mixed $Value): string
    {
        $Text = SwitchReader::Text($Value);
        return ($Text === '') ? '' : '***(' . mb_strlen($Text) . ')';
    }
}
