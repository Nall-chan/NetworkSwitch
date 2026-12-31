<?php

declare(strict_types=1);

use NetworkSwitch\Device\ArubaCxMib;
use NetworkSwitch\Device\CiscoMib;
use NetworkSwitch\Device\HpMib;
use NetworkSwitch\Device\Mib;
use NetworkSwitch\Device\MikroTikMib;
use NetworkSwitch\SNMP\BER;
use NetworkSwitch\SNMP\CommunityV2c;
use NetworkSwitch\SNMP\PDU;
use NetworkSwitch\SNMP\Transport;

require_once __DIR__ . '/../libs/SNMP.php';
require_once __DIR__ . '/../libs/SwitchReader.php';
require_once __DIR__ . '/../libs/Vendors.php';

/**
 * Nachgebildeter Switch für Tests: 52 Ports (48 mit PoE, 4 SFP), VLAN-Schnittstelle, Bündelung, ARP- und MAC-Tabelle, HP-Werte.
 * Direkt nutzbar oder als UDP-Server: php tests/SwitchSimulator.php <Port> [Protokolldatei] [JSON mit Einstellungen]
 */
class SwitchSimulator
{
    public const Read = 'test-read';
    public const Write = 'test-write';

    /** MAC, die der Switch zur Adresse 127.0.0.1 kennt */
    private const OwnMac = "\x02\x00\x00\x00\x00\x99";

    /** @var array<string, array{0: int, 1: mixed}> OID => [Tag, Wert], in MIB-Reihenfolge */
    public array $Values = [];

    /** Größte Antwort in Byte, darüber tooBig */
    public int $MaxSize = 1400;

    /** Zu große Antworten abschneiden statt tooBig zu melden */
    public bool $Truncate = false;

    /** Switch antwortet nicht */
    public bool $Silent = false;

    /** Set ausführen, aber nicht beantworten */
    public bool $SilentSet = false;

    /** error-status für jedes Set, 0 = ausführen */
    public int $SetError = 0;

    /** Vor der richtigen Antwort eine mit falscher Request-ID senden */
    public bool $WrongID = false;

    /** Prozessorlast nach RFC 2790 liefern */
    public bool $StandardCpu = false;

    /** Spalten, auf die der Switch nicht antwortet (Anfang der OID) */
    public string $SilentColumn = '';

    /** @var array<int, array{0: int, 1: string[]}> empfangene PDUs: Typ, OIDs */
    public array $Requests = [];

    /** Zeitpunkt, zu dem sysUpTime 100000 war */
    private float $Start;

    /**
     * @param bool $Hp Werte von HP liefern
     * @param string $Vendor anderer Hersteller: Aruba CX, Cisco oder MikroTik
     */
    public function __construct(public int $Ports = 52, public bool $Hp = true, public int $OwnPort = 11, public string $Vendor = '')
    {
        $this->Start = microtime(true);
        $this->Hp = $Hp && ($Vendor === '');
        $this->Build();
        $this->BuildVendor();
    }

    /**
     * Antworten auf ein Paket.
     *
     * @return string[]
     */
    public function Handle(string $Message): array
    {
        $Pos = 0;
        $Community = BER::Children(BER::Read($Message, $Pos)[1])[1][1];
        $Request = (new CommunityV2c(''))->Unwrap($Message);
        $OIDs = array_column($Request->VarBinds, 0);
        if ($this->StandardCpu && !isset($this->Values[Mib::HrProcessorLoad . '.1'])) {
            $this->Set(Mib::HrProcessorLoad . '.1', BER::Integer, 20);
            $this->Set(Mib::HrProcessorLoad . '.2', BER::Integer, 41);
        }
        $this->Requests[] = [$Request->Type, $OIDs];
        if ($this->Silent || (($this->SilentColumn !== '') && str_starts_with($OIDs[0], $this->SilentColumn))) {
            return [];
        }
        // Falsche Community: kein Paket zurück
        if (($Community !== self::Write) && (($Request->Type === PDU::Set) || ($Community !== self::Read))) {
            return [];
        }
        $this->Values[Mib::SysUpTime][1] = 100000 + (int) ((microtime(true) - $this->Start) * 100);
        $Response = new PDU(PDU::Response, $Request->RequestID, 0, 0, $Request->VarBinds);
        switch ($Request->Type) {
            case PDU::Get:
                $Response->VarBinds = array_map(fn (string $OID) => [$OID, ...($this->Values[$OID] ?? [BER::NoSuchInstance, ''])], $OIDs);
                break;
            case PDU::GetBulk:
                $Response->VarBinds = $this->Bulk($OIDs, $Request->Index);
                break;
            case PDU::Set:
                if ($this->SetError !== 0) {
                    $Response->Status = $this->SetError;
                    $Response->Index = 1;
                    break;
                }
                $this->Values[$OIDs[0]] = [BER::Integer, $Request->VarBinds[0][2]];
                if ($this->SilentSet) {
                    return [];
                }
                break;
        }
        $Wrap = new CommunityV2c($Community);
        $Answer = $Wrap->Wrap(self::Raw($Response));
        if (strlen($Answer) > $this->MaxSize) {
            $Answer = $this->Truncate ? substr($Answer, 0, $this->MaxSize) : $Wrap->Wrap(new PDU(PDU::Response, $Request->RequestID, 1));
        }
        if ($this->WrongID) {
            return [$Wrap->Wrap(new PDU(PDU::Response, $Request->RequestID ^ 1, 0, 0, [[$OIDs[0], BER::Integer, 77]])), $Answer];
        }
        return [$Answer];
    }

    /**
     * OIDs aller Anfragen.
     */
    public function RequestedOIDs(): array
    {
        return array_merge(...array_column($this->Requests, 1));
    }

    public function Set(string $OID, int $Tag, mixed $Value): void
    {
        $this->Values[$OID] = [$Tag, $Value];
        $this->Sort();
    }

    /** Entfernt alles unterhalb einer OID. */
    public function Remove(string $Prefix): void
    {
        $this->Values = array_filter($this->Values, fn ($OID) => !str_starts_with((string) $OID, $Prefix), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Zahlen und OIDs in den rohen Inhalt wandeln (PDU::Encode erwartet das außer bei INTEGER).
     */
    private static function Raw(PDU $PDU): PDU
    {
        foreach ($PDU->VarBinds as &$VarBind) {
            [, $Tag, $Value] = $VarBind;
            if ($Tag === BER::ObjectIdentifier) {
                $VarBind[2] = substr(BER::EncodeOID($Value), 2);
            } elseif (in_array($Tag, [BER::Counter32, BER::Gauge32, BER::TimeTicks, BER::Counter64], true)) {
                $VarBind[2] = substr(BER::EncodeInt($Value), 2);
            }
        }
        return $PDU;
    }

    private function Bulk(array $OIDs, int $Repetitions): array
    {
        $Keys = array_keys($this->Values);
        $Positions = [];
        foreach ($OIDs as $Column => $OID) {
            $Positions[$Column] = count($Keys);
            foreach ($Keys as $Index => $Key) {
                if (version_compare($Key, $OID) > 0) {
                    $Positions[$Column] = $Index;
                    break;
                }
            }
        }
        $Result = [];
        for ($i = 0; $i < $Repetitions; $i++) {
            foreach ($OIDs as $Column => $OID) {
                $Key = $Keys[$Positions[$Column] + $i] ?? null;
                $Result[] = ($Key === null) ? [$OID, BER::EndOfMibView, ''] : [$Key, ...$this->Values[$Key]];
            }
        }
        return $Result;
    }

    private function Sort(): void
    {
        uksort($this->Values, 'version_compare');
    }

    private function Build(): void
    {
        $V = [
            Mib::SysDescr    => [BER::OctetString, 'Test Switch 48G-PoE, revision YA.16.02'],
            Mib::SysObjectID => [BER::ObjectIdentifier, $this->Hp ? HpMib::Enterprise . '2.3.7.11.1' : '1.3.6.1.4.1.4526.100.4.1'],
            Mib::SysUpTime   => [BER::TimeTicks, 100000],
            Mib::SysName     => [BER::OctetString, "B\xFCro-Switch"],
            Mib::SysLocation => [BER::OctetString, 'Keller']
        ];
        for ($i = 1; $i <= $this->Ports; $i++) {
            $Sfp = ($this->Ports === 52) && ($i > 48);
            $Link = ($i % 3) !== 0;
            $Speed = $Sfp ? 10000 : (($i % 7 === 0) ? 100 : 1000);
            $V += $this->Interface($i, 6, 1, (string) $i, ($i === 11) ? 'SwitchOG' : (($i % 2) ? 'Port-Name ' . $i : ''), $Link, $Speed);
            $V[Mib::Dot3StatsDuplexStatus . '.' . $i] = [BER::Integer, $Link ? (($i === 14) ? 2 : 3) : 1];
            $V[Mib::IfMauType . '.' . $i . '.1'] = [BER::ObjectIdentifier, Mib::Dot3MauType . '.' . ($Sfp ? 36 : 30)];
            $V[Mib::Dot1dBasePortIfIndex . '.' . $i] = [BER::Integer, $i];
            if (!$Sfp) {
                $Delivers = $Link && ($i % 2 === 1);
                $V[Mib::PethPsePortAdminEnable . '.1.' . $i] = [BER::Integer, ($i === 20) ? 2 : 1];
                $V[Mib::PethPsePortDetectionStatus . '.1.' . $i] = [BER::Integer, ($i === 20) ? 1 : (($i === 22) ? 4 : ($Delivers ? 3 : 2))];
                $V[Mib::PethPsePortPowerClassifications . '.1.' . $i] = [BER::Integer, 1 + $i % 5];
                if ($this->Hp) {
                    $V[HpMib::HpicfPoePethPsePortActualPower . '.1.' . $i] = [BER::Integer, $Delivers ? 2000 + $i * 150 : 0];
                }
            }
        }
        // VLAN-Schnittstelle, Loopback und Ethernet ohne Buchse sind keine Ports
        $V += $this->Interface(200, 53, 2, 'DEFAULT_VLAN', '', true, 0);
        $V += $this->Interface(300, 24, 2, 'lo0', '', true, 0);
        $V += $this->Interface(301, 6, 2, 'mgmt-virtual', '', true, 0);
        $V[Mib::PethMainPsePower . '.1'] = [BER::Gauge32, 370];
        $V[Mib::PethMainPseConsumptionPower . '.1'] = [BER::Gauge32, 87];
        $Mac = implode('.', array_map('ord', str_split(self::OwnMac)));
        $V[Mib::IpNetToMediaPhysAddress . '.200.10.0.0.1'] = [BER::OctetString, "\x02\x00\x00\x00\x00\x01"];
        $V[Mib::IpNetToMediaPhysAddress . '.200.127.0.0.1'] = [BER::OctetString, self::OwnMac];
        $V[Mib::Dot1qTpFdbPort . '.1.2.0.0.0.0.1'] = [BER::Integer, 3];
        $V[Mib::Dot1qTpFdbPort . '.1.' . $Mac] = [BER::Integer, $this->OwnPort];
        if ($this->Hp) {
            $V[HpMib::HpSwitchCpuStat . '.0'] = [BER::Integer, 12];
            foreach ([1 => 5, 2 => 0, 3 => 5] as $Fan => $State) {
                $V[HpMib::HpicfFanState . '.' . $Fan] = [BER::Integer, $State];
            }
        }
        // Ende der MIB hinter allen Tabellen
        $V['1.3.6.1.6.3.1.1.6.1.0'] = [BER::Integer, 1];
        $this->Values = $V;
        $this->Sort();
    }

    /**
     * Werte der übrigen Hersteller nach ihren MIB-Dateien (keine Mitschnitte echter Geräte).
     */
    private function BuildVendor(): void
    {
        $V = [];
        switch ($this->Vendor) {
            case 'Aruba CX':
                $V[Mib::SysObjectID] = [BER::ObjectIdentifier, ArubaCxMib::Enterprise . '4.1.1.1.100'];
                $V[ArubaCxMib::SystemInfoCpu . '.6.109.111.100.117.108.101.3.49.47.49'] = [BER::Gauge32, 17];
                foreach ([1 => [4, 'ok'], 2 => [1, 'unknown'], 3 => [5, 'fault'], 4 => [2, 'empty']] as $Fan => [$State, $Text]) {
                    $V[ArubaCxMib::FanStateText . '.1.' . $Fan . '.1'] = [BER::OctetString, $Text];
                    $V[ArubaCxMib::FanStateEnum . '.1.' . $Fan . '.1'] = [BER::Integer, $State];
                }
                break;
            case 'Cisco':
                $V[Mib::SysObjectID] = [BER::ObjectIdentifier, CiscoMib::Enterprise . '1.2494'];
                $V[CiscoMib::CpuTotal1minRev . '.1'] = [BER::Gauge32, 9];
                foreach ([1005 => 1, 1006 => 2, 1007 => 5] as $Fan => $State) {
                    $V[CiscoMib::EnvMonFanState . '.' . $Fan] = [BER::Integer, $State];
                }
                foreach ([1011 => 2, 1012 => 1, 1013 => 3] as $Fan => $State) {
                    $V[CiscoMib::FanTrayOperStatus . '.' . $Fan] = [BER::Integer, $State];
                }
                break;
            case 'MikroTik':
                $V[Mib::SysObjectID] = [BER::ObjectIdentifier, MikroTikMib::Enterprise . '1'];
                // RouterOS kennt die Tabellen aus RFC 3621 nicht
                $this->Remove('1.3.6.1.2.1.105.');
                foreach ([1 => [3, 124], 2 => [2, 0], 3 => [1, 0], 4 => [5, 0]] as $Port => [$State, $Power]) {
                    $V[MikroTikMib::PoeStatus . '.' . $Port] = [BER::Integer, $State];
                    $V[MikroTikMib::PoePower . '.' . $Port] = [BER::Integer, $Power];
                }
                break;
            default:
                return;
        }
        $Power = ['Aruba CX' => ArubaCxMib::PortPowerDrawn, 'Cisco' => CiscoMib::PortPwrConsumption][$this->Vendor] ?? null;
        for ($i = 1; ($Power !== null) && ($i <= min($this->Ports, 48)); $i++) {
            $V[$Power . '.1.' . $i] = [BER::Integer, 1000 + $i * 100];
        }
        $this->Values = $V + $this->Values;
        $this->Sort();
    }

    private function Interface(int $Index, int $Type, int $Connector, string $Name, string $Alias, bool $Link, int $Speed): array
    {
        return [
            Mib::IfType . '.' . $Index             => [BER::Integer, $Type],
            Mib::IfAdminStatus . '.' . $Index      => [BER::Integer, ($Index === 12) ? 2 : 1],
            Mib::IfOperStatus . '.' . $Index       => [BER::Integer, ($Link && ($Index !== 12)) ? 1 : 2],
            Mib::IfInDiscards . '.' . $Index       => [BER::Counter32, 0],
            Mib::IfInErrors . '.' . $Index         => [BER::Counter32, ($Index === 7) ? 3 : 0],
            Mib::IfOutDiscards . '.' . $Index      => [BER::Counter32, 0],
            Mib::IfOutErrors . '.' . $Index        => [BER::Counter32, ($Index === 7) ? 4 : 0],
            Mib::IfName . '.' . $Index             => [BER::OctetString, $Name],
            Mib::IfHCInOctets . '.' . $Index       => [BER::Counter64, 5000000000 + $Index],
            Mib::IfHCOutOctets . '.' . $Index      => [BER::Counter64, 9000000000 + $Index],
            Mib::IfHighSpeed . '.' . $Index        => [BER::Gauge32, $Speed],
            Mib::IfConnectorPresent . '.' . $Index => [BER::Integer, $Connector],
            Mib::IfAlias . '.' . $Index            => [BER::OctetString, $Alias]
        ];
    }
}

/**
 * Transport ohne Netzwerk.
 */
class SimulatorTransport implements Transport
{
    private array $Queue = [];

    public function __construct(private SwitchSimulator $Switch, private string $Address = '127.0.0.1')
    {
    }

    public function Send(string $Message): void
    {
        $this->Queue = array_merge($this->Queue, $this->Switch->Handle($Message));
    }

    public function Receive(float $Timeout): ?string
    {
        return array_shift($this->Queue);
    }

    public function LocalAddress(): string
    {
        return $this->Address;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $Settings = json_decode($argv[3] ?? '{}', true);
    $Switch = new SwitchSimulator($Settings['Ports'] ?? 52, $Settings['Hp'] ?? true, $Settings['OwnPort'] ?? 11, $Settings['Vendor'] ?? '');
    foreach (array_diff_key($Settings, ['Ports' => 0, 'Hp' => 0, 'OwnPort' => 0, 'Vendor' => 0]) as $Name => $Value) {
        $Switch->$Name = $Value;
    }
    $Socket = stream_socket_server('udp://127.0.0.1:' . $argv[1], $Code, $Error, STREAM_SERVER_BIND);
    echo ($Socket === false) ? $Error : 'ready', PHP_EOL;
    while ($Socket !== false) {
        $Message = stream_socket_recvfrom($Socket, 65535, 0, $Peer);
        if (!is_string($Message) || ($Message === '')) {
            continue;
        }
        // Durchsatz: gerade Ports empfangen und senden zwischen zwei Abfragen etwas
        if (microtime(true) - ($Last ?? 0) > 2) {
            for ($i = 1; $i <= $Switch->Ports; $i++) {
                $Switch->Values[Mib::IfHCInOctets . '.' . $i][1] += random_int(0, 3000000);
                $Switch->Values[Mib::IfHCOutOctets . '.' . $i][1] += random_int(0, 9000000);
            }
            $Last = microtime(true);
        }
        foreach ($Switch->Handle($Message) as $Answer) {
            stream_socket_sendto($Socket, $Answer, 0, $Peer);
        }
        if (($argv[2] ?? '') !== '') {
            [$Type, $OIDs] = end($Switch->Requests);
            file_put_contents($argv[2], sprintf('%02X', $Type) . ' ' . implode(' ', $OIDs) . "\n", FILE_APPEND);
        }
        $Switch->Requests = [];
    }
}
