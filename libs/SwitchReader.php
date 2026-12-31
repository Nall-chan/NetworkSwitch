<?php

declare(strict_types=1);

/**
 * Lesen und Schalten eines Netzwerk-Switches mit den Standard-MIBs der RFCs, ohne Symcon-Abhängigkeit.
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
use NetworkSwitch\SNMP\SNMPException;
use NetworkSwitch\SNMP\TimeoutException;

require_once __DIR__ . '/SNMP.php';

/**
 * OIDs nach RFC. Hier stehen keine Werte eines Herstellers (siehe HpMib.php).
 */
class Mib
{
    // SNMPv2-MIB (RFC 3418)
    public const SysDescr = '1.3.6.1.2.1.1.1.0';
    public const SysObjectID = '1.3.6.1.2.1.1.2.0';
    public const SysUpTime = '1.3.6.1.2.1.1.3.0';
    public const SysName = '1.3.6.1.2.1.1.5.0';
    public const SysLocation = '1.3.6.1.2.1.1.6.0';

    // IF-MIB (RFC 2863), Index = ifIndex
    public const IfType = '1.3.6.1.2.1.2.2.1.3';
    public const IfAdminStatus = '1.3.6.1.2.1.2.2.1.7';
    public const IfOperStatus = '1.3.6.1.2.1.2.2.1.8';
    public const IfInDiscards = '1.3.6.1.2.1.2.2.1.13';
    public const IfInErrors = '1.3.6.1.2.1.2.2.1.14';
    public const IfOutDiscards = '1.3.6.1.2.1.2.2.1.19';
    public const IfOutErrors = '1.3.6.1.2.1.2.2.1.20';
    public const IfName = '1.3.6.1.2.1.31.1.1.1.1';
    public const IfHCInOctets = '1.3.6.1.2.1.31.1.1.1.6';
    public const IfHCOutOctets = '1.3.6.1.2.1.31.1.1.1.10';
    public const IfHighSpeed = '1.3.6.1.2.1.31.1.1.1.15';
    public const IfConnectorPresent = '1.3.6.1.2.1.31.1.1.1.17';
    public const IfAlias = '1.3.6.1.2.1.31.1.1.1.18';
    /** Index = obere und untere Schnittstelle (Mitglieder einer Bündelung) */
    public const IfStackStatus = '1.3.6.1.2.1.31.1.2.1.3';

    // EtherLike-MIB (RFC 3635), MAU-MIB (RFC 4836)
    public const Dot3StatsDuplexStatus = '1.3.6.1.2.1.10.7.2.1.19';
    public const IfMauType = '1.3.6.1.2.1.26.2.1.1.3';
    /** Zweig der Werte von ifMauType (IANA-MAU-MIB) */
    public const Dot3MauType = '1.3.6.1.2.1.26.4';

    // POWER-ETHERNET-MIB (RFC 3621), Index = Gruppe und Port
    public const PethPsePortAdminEnable = '1.3.6.1.2.1.105.1.1.1.3';
    public const PethPsePortDetectionStatus = '1.3.6.1.2.1.105.1.1.1.6';
    public const PethPsePortPowerClassifications = '1.3.6.1.2.1.105.1.1.1.10';
    public const PethMainPsePower = '1.3.6.1.2.1.105.1.3.1.1.2';
    public const PethMainPseConsumptionPower = '1.3.6.1.2.1.105.1.3.1.1.4';

    // BRIDGE-MIB (RFC 4188), Q-BRIDGE-MIB (RFC 4363)
    public const Dot1dBasePortIfIndex = '1.3.6.1.2.1.17.1.4.1.2';
    public const Dot1dTpFdbPort = '1.3.6.1.2.1.17.4.3.1.2';
    public const Dot1qTpFdbPort = '1.3.6.1.2.1.17.7.1.2.2.1.2';

    // HOST-RESOURCES-MIB (RFC 2790), Index = Prozessor: Last in % (Mittel der letzten Minute)
    public const HrProcessorLoad = '1.3.6.1.2.1.25.3.3.1.2';

    // IP-MIB (RFC 4293)
    public const IpNetToMediaPhysAddress = '1.3.6.1.2.1.4.22.1.2';
    public const IpNetToPhysicalPhysAddress = '1.3.6.1.2.1.4.35.1.4';
}

/**
 * Werte der Objekte.
 */
class MibValue
{
    /**
     * ifType für Ethernet: 6. Die Werte 62, 69 und 117 sind seit RFC 3635 durch 6 ersetzt,
     * ältere Geräte melden sie noch.
     */
    public const EthernetTypes = [6, 62, 69, 117];

    /** TruthValue und die Schalter ifAdminStatus und pethPsePortAdminEnable: 1 = ja/an, 2 = nein/aus */
    public const On = 1;
    public const Off = 2;

    /** dot3StatsDuplexStatus => Wert der Kachel (1 halb, 2 voll) */
    public const Duplex = [2 => 1, 3 => 2];

    /** pethPsePortDetectionStatus: liefert */
    public const PoeDelivering = 3;

    /**
     * Anschlussart der Kachel je Nummer aus der IANA-MAU-MIB: 0 = RJ45, 1 = SFP, 2 = SFP+.
     * Was hier fehlt, bleibt unbekannt.
     */
    public const Phys = [
        // 10/100/1000BASE-T, 10GBASE-T
        5 => 0, 10 => 0, 11 => 0, 14 => 0, 15 => 0, 16 => 0, 19 => 0, 20 => 0, 29 => 0, 30 => 0, 54 => 0,
        // 1000BASE-X/LX/SX/CX/BX
        21 => 1, 22 => 1, 23 => 1, 24 => 1, 25 => 1, 26 => 1, 27 => 1, 28 => 1, 47 => 1, 48 => 1, 49 => 1,
        // 10GBASE-X/R/ER/LR/SR/LRM
        31 => 2, 33 => 2, 34 => 2, 35 => 2, 36 => 2, 55 => 2
    ];

    /** Anschlussart Combo der Kachel (mehrere MAUs mit verschiedenen Arten) */
    public const PhysCombo = 3;

    /** Anschlussart eines leeren Modulschachts */
    public const PhysSfp = 1;
    public const PhysSfpPlus = 2;
}

/**
 * Zusätzliche Werte eines Herstellers. Der Kern kennt nur diese Schnittstelle.
 */
interface VendorValues
{
    /**
     * Name des Herstellers für das Formular.
     */
    public static function Name(): string;

    /**
     * Passt das Gerät zum Hersteller?
     */
    public static function Supports(string $ObjectID): bool;

    /**
     * Spalten für die Testdaten: nur lesbare Objekte ohne Namen, Adressen und Seriennummern des Nutzers.
     *
     * @return string[]
     */
    public static function TestColumns(): array;

    /**
     * Ergänzt den Stand um die Werte des Herstellers. Fehlt ein Wert, bleiben die übrigen erhalten.
     *
     * @param array $State Stand aus SwitchReader::Read
     * @param \Closure $Walk function (string $Name, array $Columns): ?array, null = nicht lesbar
     */
    public static function Extend(array $State, \Closure $Walk): array;
}

/**
 * Liest den Stand eines Switches und schaltet Ports und PoE.
 */
class SwitchReader
{
    /** Pause zwischen Aus und An beim PoE-Neustart in Sekunden */
    public const PoeRestartDelay = 3;

    /**
     * @param Client $Client SNMP-Zugang
     * @param \Closure $Log Ausgabe für Debug: function (string $Name, string $Text): void
     * @param class-string<VendorValues>[] $Vendors Hersteller, deren Zusatzwerte gelesen werden dürfen, leer = keine
     */
    public function __construct(private Client $Client, private \Closure $Log, private array $Vendors = [])
    {
    }

    /**
     * Vollständiger Stand des Switches.
     *
     * Die erste Anfrage prüft die Erreichbarkeit; bleibt sie erfolglos, folgt keine weitere (TimeoutException).
     * PoE, Duplex, Anschlussart, CPU und Herstellerwerte sind Zusatzwerte: Fehlen sie, stehen sie nicht im Ergebnis.
     *
     * @return array{uptime: int, descr: string, objectId: string, name: string, location: string, ports: array<int, array>}
     *               zusätzlich poeUsed, poeTotal (W), cpu (%), fans (Nummer => Zustand), wenn der Switch sie liefert;
     *               cpuVendor = true, wenn es die CPU-Last nur als Wert des Herstellers gibt
     */
    public function Read(): array
    {
        $System = $this->Client->Get([Mib::SysUpTime, Mib::SysObjectID, Mib::SysDescr, Mib::SysName, Mib::SysLocation]);
        if (!is_int($System[Mib::SysUpTime])) {
            throw new ParseException('sysUpTime is missing');
        }
        $Columns = $this->Client->Walk([
            Mib::IfType, Mib::IfConnectorPresent, Mib::IfAdminStatus, Mib::IfOperStatus, Mib::IfHighSpeed, Mib::IfName,
            Mib::IfHCInOctets, Mib::IfHCOutOctets, Mib::IfInErrors, Mib::IfOutErrors, Mib::IfInDiscards, Mib::IfOutDiscards,
            Mib::IfAlias
        ]);
        $BasePorts = $this->Optional('Bridge ports', [Mib::Dot1dBasePortIfIndex])[Mib::Dot1dBasePortIfIndex] ?? [];
        $State = [
            'uptime'   => $System[Mib::SysUpTime],
            'objectId' => (string) $System[Mib::SysObjectID],
            'descr'    => self::Text($System[Mib::SysDescr]),
            'name'     => self::Text($System[Mib::SysName]),
            'location' => self::Text($System[Mib::SysLocation]),
            'ports'    => self::Ports($Columns, $BasePorts)
        ];
        $State = $this->AddLinkDetails($State);
        $State = $this->AddPoe($State);
        $State = $this->AddCpu($State);
        $Standard = isset($State['cpu']);
        foreach ($this->Vendors as $Vendor) {
            if ($Vendor::Supports($State['objectId'])) {
                $State = $Vendor::Extend($State, fn (string $Name, array $Names): ?array => $this->Optional($Name, $Names));
                break;
            }
        }
        if (isset($State['cpu'])) {
            $State['cpuVendor'] = !$Standard;
        }
        return $State;
    }

    /**
     * Ports, hinter denen das eigene System hängt: eigene Adresse → MAC (ARP-Tabelle) → Port (MAC-Tabelle).
     * Ist der gelernte Port eine Bündelung, zählen alle ihre Mitglieder.
     *
     * @param array<int, array> $Ports Ports aus Read
     * @return int[] leer, wenn die Erkennung nicht möglich ist
     */
    public function FindOwnPorts(array $Ports): array
    {
        $Address = @inet_pton($this->Client->LocalAddress());
        if ($Address === false) {
            return [];
        }
        $Mac = $this->FindMac($Address);
        if ($Mac === null) {
            ($this->Log)('Own port', 'own address not in the ARP table of the switch');
            return [];
        }
        $Suffix = implode('.', array_map('ord', str_split($Mac)));
        $BridgePorts = [];
        $Simple = $this->Client->Get([Mib::Dot1dTpFdbPort . '.' . $Suffix]);
        if (is_int(reset($Simple))) {
            $BridgePorts[] = reset($Simple);
        } else {
            // Index = FDB-ID und MAC
            foreach ($this->Optional('MAC table', [Mib::Dot1qTpFdbPort])[Mib::Dot1qTpFdbPort] ?? [] as $Index => $Port) {
                if (str_ends_with((string) $Index, '.' . $Suffix)) {
                    $BridgePorts[] = $Port;
                }
            }
        }
        $BridgePorts = array_unique(array_filter($BridgePorts));
        if (count($BridgePorts) === 0) {
            ($this->Log)('Own port', 'own MAC not in the MAC table of the switch');
            return [];
        }
        $BasePorts = $this->Optional('Bridge ports', [Mib::Dot1dBasePortIfIndex])[Mib::Dot1dBasePortIfIndex] ?? [];
        $Numbers = array_column(array_map(fn (int $Number, array $Port) => [$Port['index'], $Number], array_keys($Ports), $Ports), 1, 0);
        $Result = [];
        foreach ($BridgePorts as $BridgePort) {
            $IfIndex = $BasePorts[$BridgePort] ?? null;
            if ($IfIndex === null) {
                continue;
            }
            if (isset($Numbers[$IfIndex])) {
                $Result[] = $Numbers[$IfIndex];
                continue;
            }
            foreach (array_keys($this->Optional('Trunk members', [Mib::IfStackStatus . '.' . $IfIndex])[Mib::IfStackStatus . '.' . $IfIndex] ?? []) as $Member) {
                if (isset($Numbers[$Member])) {
                    $Result[] = $Numbers[$Member];
                }
            }
        }
        sort($Result);
        return array_values(array_unique($Result));
    }

    /**
     * Schaltet einen Port und liest den Zustand zurück.
     *
     * @return bool Zustand laut Switch nach dem Schalten
     */
    public function SetPortEnabled(array $Port, bool $Enable): bool
    {
        return $this->SwitchAndRead(Mib::IfAdminStatus . '.' . $Port['index'], $Enable);
    }

    /**
     * Schaltet PoE an einem Port und liest den Zustand zurück.
     *
     * @return bool Zustand laut Switch nach dem Schalten
     */
    public function SetPortPoe(array $Port, bool $Enable): bool
    {
        return $this->SwitchAndRead(Mib::PethPsePortAdminEnable . '.' . $Port['poeIndex'], $Enable);
    }

    /**
     * Empfangs- und Senderate je Port in Mbit/s aus zwei Ständen.
     * Ohne vorherigen Stand, nach einem Neustart des Switches oder einem Überlauf gibt es keinen Wert.
     *
     * @param array $State neuer Stand
     * @param array $Last [uptime, Ports => [in, out]] des vorherigen Stands
     * @return array<int, array{rx: float, tx: float}>
     */
    public static function Rates(array $State, array $Last): array
    {
        $Ticks = $State['uptime'] - ($Last['uptime'] ?? $State['uptime']);
        if ($Ticks <= 0) {
            return [];
        }
        $Result = [];
        foreach ($State['ports'] as $Number => $Port) {
            [$In, $Out] = $Last['octets'][$Number] ?? [null, null];
            if (!is_int($In) || !is_int($Out) || !is_int($Port['in']) || !is_int($Port['out']) || ($Port['in'] < $In) || ($Port['out'] < $Out)) {
                continue;
            }
            // Byte je Hundertstelsekunde → Mbit/s
            $Result[$Number] = [
                'rx' => round(($Port['in'] - $In) * 800 / $Ticks / 1000000, 3),
                'tx' => round(($Port['out'] - $Out) * 800 / $Ticks / 1000000, 3)
            ];
        }
        return $Result;
    }

    /**
     * Eingabe „1, 5; 9“ als Liste von Portnummern.
     *
     * @return int[]
     */
    public static function ParsePorts(string $Text): array
    {
        preg_match_all('/\d+/', $Text, $Match);
        return array_values(array_unique(array_map('intval', $Match[0])));
    }

    /**
     * Text des Switches als gültiges UTF-8 ohne Steuerzeichen (außer Zeilenumbruch).
     */
    public static function Text(mixed $Value): string
    {
        $Text = is_string($Value) ? $Value : '';
        if (!mb_check_encoding($Text, 'UTF-8')) {
            $Text = mb_convert_encoding($Text, 'UTF-8', 'ISO-8859-1');
        }
        return trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $Text));
    }

    /**
     * Echte Buchsen aus den Spalten der Schnittstellen, Schlüssel = Portnummer.
     *
     * @param array<string, array> $Columns Spalten aus IF-MIB
     * @param array<int, int> $BasePorts Portnummer der Brücke => ifIndex
     */
    private static function Ports(array $Columns, array $BasePorts): array
    {
        $Names = [];
        foreach ($Columns[Mib::IfType] as $Index => $Type) {
            // Fehlt ifConnectorPresent, zählt nur der Typ.
            if (in_array($Type, MibValue::EthernetTypes, true) && (($Columns[Mib::IfConnectorPresent][$Index] ?? MibValue::On) === MibValue::On)) {
                $Names[$Index] = self::Text($Columns[Mib::IfName][$Index] ?? '');
            }
        }
        $Ports = [];
        foreach (self::PortNumbers($Names, $BasePorts) as $Index => $Number) {
            $Link = ($Columns[Mib::IfOperStatus][$Index] ?? 0) === 1;
            $Speed = $Columns[Mib::IfHighSpeed][$Index] ?? null;
            $Ports[$Number] = [
                'index'    => $Index,
                'name'     => self::Text($Columns[Mib::IfAlias][$Index] ?? ''),
                'enable'   => ($Columns[Mib::IfAdminStatus][$Index] ?? MibValue::On) !== MibValue::Off,
                'link'     => $Link,
                'speed'    => $Link ? $Speed : 0,
                'maxSpeed' => $Speed,
                'in'       => $Columns[Mib::IfHCInOctets][$Index] ?? null,
                'out'      => $Columns[Mib::IfHCOutOctets][$Index] ?? null,
                'errors'   => self::Sum($Columns[Mib::IfInErrors][$Index] ?? null, $Columns[Mib::IfOutErrors][$Index] ?? null),
                'discards' => self::Sum($Columns[Mib::IfInDiscards][$Index] ?? null, $Columns[Mib::IfOutDiscards][$Index] ?? null)
            ];
        }
        ksort($Ports);
        return $Ports;
    }

    /**
     * Portnummer je ifIndex. ifIndex ist nicht allgemein die Portnummer.
     * Reihenfolge: Zahl am Ende von ifName, dann die Nummer der Brücke, sonst ifIndex. Ein Weg gilt nur, wenn er
     * für alle Ports eine eindeutige Nummer liefert. ifName zuerst, weil Ports einer Bündelung in der Tabelle der
     * Brücke fehlen: Eine neue Bündelung darf die Nummern (und damit den Schutz der Ports) nicht verschieben.
     *
     * @param array<int, string> $Names ifIndex => ifName
     * @return array<int, int> ifIndex => Portnummer
     */
    private static function PortNumbers(array $Names, array $BasePorts): array
    {
        $ByName = [];
        foreach ($Names as $Index => $Name) {
            if (preg_match('/(\d+)$/', $Name, $Match)) {
                $ByName[$Index] = (int) $Match[1];
            }
        }
        $ByBridge = array_intersect_key(array_flip(array_filter($BasePorts, 'is_int')), $Names);
        foreach ([$ByName, $ByBridge] as $Numbers) {
            if ((count($Numbers) === count($Names)) && (count(array_unique($Numbers)) === count($Names))) {
                return $Numbers;
            }
        }
        return array_combine(array_keys($Names), array_keys($Names));
    }

    private static function Sum(?int $A, ?int $B): ?int
    {
        return (($A === null) && ($B === null)) ? null : (int) $A + (int) $B;
    }

    /**
     * Duplex und Anschlussart.
     */
    private function AddLinkDetails(array $State): array
    {
        $Duplex = $this->Optional('Duplex', [Mib::Dot3StatsDuplexStatus])[Mib::Dot3StatsDuplexStatus] ?? [];
        $Phys = [];
        $Reported = [];
        // Index = ifIndex und MAU-Nummer
        foreach ($this->Optional('Connector type', [Mib::IfMauType])[Mib::IfMauType] ?? [] as $Index => $Type) {
            $Reported[(int) $Index] = true;
            $Type = (string) $Type;
            if (str_starts_with($Type, Mib::Dot3MauType . '.')) {
                $Kind = MibValue::Phys[(int) substr($Type, strlen(Mib::Dot3MauType) + 1)] ?? null;
                if ($Kind !== null) {
                    $Phys[(int) $Index][] = $Kind;
                }
            }
        }
        // Meldet der Switch auch Ports ohne Verbindung, ist ein Port ohne Eintrag ein leerer Modulschacht (Aruba 2930F)
        $ReportsUnlinked = array_filter($State['ports'], fn (array $Port): bool => !$Port['link'] && isset($Reported[$Port['index']])) !== [];
        foreach ($State['ports'] as &$Port) {
            $Kinds = array_values(array_unique($Phys[$Port['index']] ?? []));
            $Port['duplex'] = $Port['link'] ? (MibValue::Duplex[$Duplex[$Port['index']] ?? 0] ?? null) : null;
            $Port['phys'] = (count($Kinds) > 1) ? MibValue::PhysCombo : ($Kinds[0] ?? null);
            if ($ReportsUnlinked && !$Port['link'] && !isset($Reported[$Port['index']])) {
                $Port['phys'] = ($Port['maxSpeed'] >= 10000) ? MibValue::PhysSfpPlus : MibValue::PhysSfp;
            }
        }
        unset($Port);
        return $State;
    }

    /**
     * CPU-Last nach RFC 2790: Mittel über alle Prozessoren. Viele Switches liefern sie nicht.
     */
    private function AddCpu(array $State): array
    {
        $Loads = array_filter(
            $this->Optional('CPU', [Mib::HrProcessorLoad])[Mib::HrProcessorLoad] ?? [],
            fn (mixed $Load): bool => is_int($Load) && ($Load >= 0) && ($Load <= 100)
        );
        if (count($Loads) > 0) {
            $State['cpu'] = (int) round(array_sum($Loads) / count($Loads));
        }
        return $State;
    }

    /**
     * PoE je Port und des ganzen Switches.
     */
    private function AddPoe(array $State): array
    {
        $Columns = $this->Optional('PoE ports', [Mib::PethPsePortAdminEnable, Mib::PethPsePortDetectionStatus, Mib::PethPsePortPowerClassifications]) ?? [];
        $Rows = $Columns[Mib::PethPsePortAdminEnable] ?? [];
        foreach (self::PoePortNumbers(array_keys($Rows), $State['ports']) as $Index => $Number) {
            $Status = $Columns[Mib::PethPsePortDetectionStatus][$Index] ?? null;
            $Class = $Columns[Mib::PethPsePortPowerClassifications][$Index] ?? null;
            $State['ports'][$Number]['poeIndex'] = $Index;
            $State['ports'][$Number]['poeEnable'] = $Rows[$Index] === MibValue::On;
            $State['ports'][$Number]['poeState'] = $Status;
            // Klasse nur gültig, solange der Port liefert; 1 bis 5 = Klasse 0 bis 4
            $State['ports'][$Number]['poeClass'] = (($Status === MibValue::PoeDelivering) && is_int($Class) && ($Class >= 1)) ? $Class - 1 : null;
        }
        $Main = $this->Optional('PoE power', [Mib::PethMainPsePower, Mib::PethMainPseConsumptionPower]) ?? [];
        foreach (['poeTotal' => Mib::PethMainPsePower, 'poeUsed' => Mib::PethMainPseConsumptionPower] as $Key => $Column) {
            if (count($Main[$Column] ?? []) > 0) {
                $State[$Key] = array_sum($Main[$Column]);
            }
        }
        return $State;
    }

    /**
     * Ordnet die PoE-Ports (Index = Gruppe.Port) den Ports zu. Bei einer Gruppe ist der Port die Portnummer,
     * bei mehreren (Stapel) nur eindeutig, wenn der Switch dort ifIndex verwendet.
     *
     * @param string[] $Indexes
     * @return array<string, int> Index => Portnummer
     */
    private static function PoePortNumbers(array $Indexes, array $Ports): array
    {
        $Groups = array_unique(array_map(fn (string $Index) => (int) $Index, array_map('strval', $Indexes)));
        $ByIfIndex = array_flip(array_column($Ports, 'index'));
        $Numbers = array_keys($Ports);
        $Result = [];
        foreach ($Indexes as $Index) {
            $Port = (int) substr((string) strrchr((string) $Index, '.'), 1);
            if (count($Groups) === 1) {
                if (isset($Ports[$Port])) {
                    $Result[$Index] = $Port;
                }
            } elseif (isset($ByIfIndex[$Port])) {
                $Result[$Index] = $Numbers[$ByIfIndex[$Port]];
            }
        }
        return (count($Result) === count(array_unique($Result))) ? $Result : [];
    }

    /**
     * MAC zu einer Adresse aus der ARP- bzw. Nachbartabelle des Switches.
     */
    private function FindMac(string $Address): ?string
    {
        $Octets = implode('.', array_map('ord', str_split($Address)));
        $Tables = (strlen($Address) === 4)
            // Index = ifIndex und Adresse bzw. ifIndex, Adresstyp, Länge und Adresse
            ? [Mib::IpNetToMediaPhysAddress => '.' . $Octets, Mib::IpNetToPhysicalPhysAddress => '.1.4.' . $Octets]
            : [Mib::IpNetToPhysicalPhysAddress => '.2.16.' . $Octets];
        foreach ($Tables as $Column => $Suffix) {
            foreach ($this->Optional('ARP table', [$Column])[$Column] ?? [] as $Index => $Mac) {
                if (str_ends_with((string) $Index, $Suffix) && is_string($Mac) && (strlen($Mac) === 6)) {
                    return $Mac;
                }
            }
        }
        return null;
    }

    /**
     * Schreibt an/aus und liest zurück. Ein Set ohne Antwort wird nicht wiederholt, es zählt der gelesene Zustand.
     */
    private function SwitchAndRead(string $OID, bool $Enable): bool
    {
        $Missing = null;
        try {
            $this->Client->SetInteger($OID, $Enable ? MibValue::On : MibValue::Off);
        } catch (TimeoutException $Error) {
            $Missing = $Error;
        }
        $Value = $this->Client->Get([$OID])[$OID];
        if (!is_int($Value)) {
            throw new ParseException('state cannot be read');
        }
        $State = $Value !== MibValue::Off;
        if (($Missing !== null) && ($State !== $Enable)) {
            // Der Switch antwortet auf Lesen, aber nicht auf Schreiben: meist eine falsche Schreib-Community.
            throw new NoWriteResponseException('no response to set');
        }
        return $State;
    }

    /**
     * Zusatzwerte lesen. Kennt der Switch sie nicht, läuft die Abfrage ohne sie weiter; antwortet er gar nicht mehr,
     * bricht sie ab.
     *
     * @return array<string, array>|null null, wenn die Werte nicht lesbar sind
     */
    private function Optional(string $Name, array $Columns): ?array
    {
        try {
            $Result = $this->Client->Walk($Columns);
            if (count(array_filter($Result)) === 0) {
                ($this->Log)($Name, 'not supported');
            }
            return $Result;
        } catch (TimeoutException $Error) {
            ($this->Log)($Name, $Error->getMessage());
            // Nur diese Tabelle ohne Antwort oder das ganze Gerät?
            $this->Client->Get([Mib::SysUpTime]);
        } catch (ErrorStatusException | ParseException $Error) {
            ($this->Log)($Name, $Error->getMessage());
        }
        return null;
    }
}

/**
 * Ein Set blieb ohne Antwort und ohne Wirkung.
 */
class NoWriteResponseException extends SNMPException
{
}
