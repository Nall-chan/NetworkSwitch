<?php

declare(strict_types=1);

use NetworkSwitch\Device\ArubaCxMib;
use NetworkSwitch\Device\CiscoMib;
use NetworkSwitch\Device\HpMib;
use NetworkSwitch\Device\Mib;
use NetworkSwitch\Device\MikroTikMib;
use NetworkSwitch\Device\NoWriteResponseException;
use NetworkSwitch\Device\SwitchReader;
use NetworkSwitch\Device\TestData;
use NetworkSwitch\Device\Vendors;
use NetworkSwitch\SNMP\BER;
use NetworkSwitch\SNMP\Client;
use NetworkSwitch\SNMP\CommunityV2c;
use NetworkSwitch\SNMP\ErrorStatusException;
use NetworkSwitch\SNMP\ParseException;
use NetworkSwitch\SNMP\PDU;
use NetworkSwitch\SNMP\SNMPException;
use NetworkSwitch\SNMP\TimeoutException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SwitchSimulator.php';
require_once __DIR__ . '/../libs/TestData.php';
require_once __DIR__ . '/../libs/Vendors.php';

/**
 * Tests von Kodierung, SNMP-Manager und Auswertung ohne Symcon und ohne Netzwerk.
 */
class SNMPTest extends TestCase
{
    private array $Log = [];

    public function testOIDEncoding(): void
    {
        // Referenz: 1.3.6.1.4.1.2680.1.2.7.3.2.0 (mehrere Byte je Teil)
        $this->assertSame('060d2b0601040194780102070302' . '00', bin2hex(BER::EncodeOID('1.3.6.1.4.1.2680.1.2.7.3.2.0')));
        foreach (['1.3.6.1.2.1.1.3.0', '1.3.127.128.16383.16384.4294967295', '2.999.3', '0.39.1'] as $OID) {
            $this->assertSame($OID, BER::OID(substr(BER::EncodeOID($OID), 2)));
        }
        $this->expectException(SNMPException::class);
        BER::EncodeOID('1.3.x');
    }

    public function testGetRequestBytes(): void
    {
        // Von Hand nach RFC 1901/3416: Get sysDescr.0, Community public, Request-ID 0x01020304
        $PDU = new PDU(PDU::Get, 0x01020304, 0, 0, [['1.3.6.1.2.1.1.1.0', BER::Null, '']]);
        $this->assertSame(
            '3029' . '020101' . '04067075626c6963' . 'a01c' . '020401020304' . '020100' . '020100' . '300e' . '300c' . '06082b06010201010100' . '0500',
            bin2hex((new CommunityV2c('public'))->Wrap($PDU))
        );
        // GetBulk: non-repeaters 0, max-repetitions 10
        $this->assertStringContainsString('a5' . '1c' . '020401020304' . '020100' . '02010a', bin2hex((new CommunityV2c('public'))->Wrap(new PDU(PDU::GetBulk, 0x01020304, 0, 10, $PDU->VarBinds))));
        // Set ifAdminStatus.5 = 2
        $this->assertStringEndsWith('060a2b060102010202010705' . '020102', bin2hex((new CommunityV2c('x'))->Wrap(new PDU(PDU::Set, 1, 0, 0, [['1.3.6.1.2.1.2.2.1.7.5', BER::Integer, 2]]))));
    }

    public function testCounter64(): void
    {
        $this->assertSame(0x0102030405060708, BER::UInt(hex2bin('0102030405060708')));
        $this->assertSame(PHP_INT_MAX, BER::UInt(hex2bin('7fffffffffffffff')));
        // führendes Nullbyte, weil der Wert vorzeichenlos ist
        $this->assertSame(0xFFFFFFFF, BER::UInt(hex2bin('00ffffffff')));
        $this->assertSame(0, BER::UInt("\x00"));
        // größer als PHP_INT_MAX: kein Wert statt eines falschen
        $this->assertNull(BER::UInt(hex2bin('008000000000000000')));
    }

    public function testInteger(): void
    {
        foreach ([0, 1, 127, 128, 255, 256, -1, -128, -129, 2147483647, -2147483648] as $Value) {
            $this->assertSame($Value, BER::Int(substr(BER::EncodeInt($Value), 2)));
        }
        $this->assertSame('02020080', bin2hex(BER::EncodeInt(128)));
    }

    public function testTruncatedPackets(): void
    {
        $Security = new CommunityV2c('public');
        $Message = $Security->Wrap(new PDU(PDU::Response, 5, 0, 0, [['1.3.6.1.2.1.1.3.0', BER::Integer, 9]]));
        for ($Length = 0; $Length < strlen($Message); $Length++) {
            try {
                $Security->Unwrap(substr($Message, 0, $Length));
                $this->fail('truncated packet accepted: ' . $Length);
            } catch (ParseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testWalkWithBulk(): void
    {
        $Switch = new SwitchSimulator();
        $Result = $this->Client($Switch)->Walk([Mib::IfType, Mib::IfAlias]);
        $this->assertCount(55, $Result[Mib::IfType]);
        $this->assertSame('SwitchOG', $Result[Mib::IfAlias][11]);
        $this->assertSame(range(1, 52), array_slice(array_keys($Result[Mib::IfType]), 0, 52));
        // 55 Zeilen zu je 10 Wiederholungen
        $this->assertLessThanOrEqual(7, count($Switch->Requests));
    }

    public function testTooBigAndTruncatedAnswersReduceRepetitions(): void
    {
        $Expected = $this->Client(new SwitchSimulator())->Walk([Mib::IfType, Mib::IfName, Mib::IfAlias]);
        foreach ([false, true] as $Truncate) {
            $Switch = new SwitchSimulator();
            $Switch->MaxSize = 200;
            $Switch->Truncate = $Truncate;
            $this->assertSame($Expected, $this->Client($Switch)->Walk([Mib::IfType, Mib::IfName, Mib::IfAlias]));
        }
        // Selbst eine Zeile mit drei Spalten passt nicht: weniger Spalten je Anfrage
        $Switch = new SwitchSimulator();
        $Switch->MaxSize = 70;
        $this->assertSame($Expected, $this->Client($Switch)->Walk([Mib::IfType, Mib::IfName, Mib::IfAlias]));
    }

    public function testWrongRequestIDIsIgnored(): void
    {
        $Switch = new SwitchSimulator();
        $Switch->WrongID = true;
        $this->assertSame([Mib::PethMainPsePower . '.1' => 370], $this->Client($Switch)->Get([Mib::PethMainPsePower . '.1']));
    }

    public function testMissingValueIsNull(): void
    {
        $this->assertSame(['1.3.6.1.2.1.99.1' => null], $this->Client(new SwitchSimulator())->Get(['1.3.6.1.2.1.99.1']));
    }

    public function testSilentSwitchStopsAfterFirstRequest(): void
    {
        $Switch = new SwitchSimulator();
        $Switch->Silent = true;
        try {
            $this->Reader($Switch)->Read();
            $this->fail('no exception');
        } catch (TimeoutException) {
            // dieselbe Anfrage, einmal wiederholt
            $this->assertCount(Client::Tries, $Switch->Requests);
            $this->assertSame($Switch->Requests[0], $Switch->Requests[1]);
        }
    }

    public function testRead(): void
    {
        $State = $this->Reader(new SwitchSimulator())->Read();
        $this->assertSame('Büro-Switch', $State['name']);
        $this->assertSame(range(1, 52), array_keys($State['ports']));
        $this->assertSame(370, $State['poeTotal']);
        $this->assertSame(87, $State['poeUsed']);
        $Port = $State['ports'][11];
        $this->assertSame(['SwitchOG', true, true, 1000, 2, 0], [$Port['name'], $Port['enable'], $Port['link'], $Port['speed'], $Port['duplex'], $Port['phys']]);
        $this->assertSame([true, 3, 1], [$Port['poeEnable'], $Port['poeState'], $Port['poeClass']]);
        $this->assertSame(1, $State['ports'][14]['duplex']);
        // Klasse nur gültig, solange der Port liefert
        $this->assertNull($State['ports'][8]['poeClass']);
        $this->assertFalse($State['ports'][12]['enable']);
        $this->assertSame(0, $State['ports'][3]['speed']);
        $this->assertSame(7, $State['ports'][7]['errors']);
        $this->assertSame(2, $State['ports'][49]['phys']);
        $this->assertArrayNotHasKey('poeIndex', $State['ports'][49]);
    }

    public function testEmptyModuleSlots(): void
    {
        $Switch = new SwitchSimulator();
        // Port 51 ohne Verbindung und ohne Medientyp: leerer Schacht
        $Switch->Remove(Mib::IfMauType . '.51');
        $State = $this->Reader($Switch)->Read();
        $this->assertFalse($State['ports'][51]['link']);
        $this->assertSame([0, 2, 2], [$State['ports'][3]['phys'], $State['ports'][49]['phys'], $State['ports'][51]['phys']]);
        // Meldet der Switch nur verbundene Ports, bleibt der Typ der übrigen unbekannt
        foreach ($State['ports'] as $Number => $Port) {
            if (!$Port['link']) {
                $Switch->Remove(Mib::IfMauType . '.' . $Number . '.');
            }
        }
        $State = $this->Reader($Switch)->Read();
        $this->assertSame([0, null, null], [$State['ports'][1]['phys'], $State['ports'][3]['phys'], $State['ports'][51]['phys']]);
    }

    public function testVendorValuesOnlyWithOptionAndMatchingDevice(): void
    {
        $Hp = fn (SwitchSimulator $Switch) => array_filter($Switch->RequestedOIDs(), fn ($OID) => str_starts_with($OID, '1.3.6.1.4.1.'));
        $Switch = new SwitchSimulator();
        $State = $this->Reader($Switch)->Read();
        $this->assertSame([], $Hp($Switch));
        $this->assertArrayNotHasKey('cpu', $State);
        $this->assertArrayNotHasKey('poe', $State['ports'][11]);

        $State = $this->Reader($Switch, Vendors::All)->Read();
        $this->assertSame(12, $State['cpu']);
        $this->assertSame([1 => 5, 2 => 0, 3 => 5], $State['fans']);
        $this->assertSame(3.7, $State['ports'][11]['poe']);
        foreach ($Hp($Switch) as $OID) {
            $this->assertStringStartsWith(HpMib::Enterprise, $OID);
        }

        $Other = new SwitchSimulator(Hp: false);
        $this->Reader($Other, Vendors::All)->Read();
        $this->assertSame([], $Hp($Other));

        // Fehlt ein Wert, laufen die übrigen weiter
        $Switch->Remove(HpMib::HpSwitchCpuStat);
        $State = $this->Reader($Switch, Vendors::All)->Read();
        $this->assertArrayNotHasKey('cpu', $State);
        $this->assertCount(3, $State['fans']);
    }

    public function testStandardCpu(): void
    {
        $Switch = new SwitchSimulator(8);
        $Switch->StandardCpu = true;
        // Mittel beider Prozessoren
        $State = $this->Reader($Switch)->Read();
        $this->assertSame([31, false], [$State['cpu'], $State['cpuVendor']]);
        // Der Wert des Herstellers geht vor, der Standard bleibt als Quelle bekannt
        $State = $this->Reader($Switch, Vendors::All)->Read();
        $this->assertSame([12, false], [$State['cpu'], $State['cpuVendor']]);
        $State = $this->Reader(new SwitchSimulator(8), Vendors::All)->Read();
        $this->assertSame([12, true], [$State['cpu'], $State['cpuVendor']]);
    }

    public function testVendorDetection(): void
    {
        $this->assertSame(HpMib::class, Vendors::Find('1.3.6.1.4.1.11.2.3.7.11.1'));
        $this->assertSame(ArubaCxMib::class, Vendors::Find('1.3.6.1.4.1.47196.4.1.1.1.100'));
        $this->assertSame(CiscoMib::class, Vendors::Find('1.3.6.1.4.1.9.1.2494'));
        $this->assertSame(MikroTikMib::class, Vendors::Find('1.3.6.1.4.1.14988.1'));
        // Cisco Small Business hat andere Tabellen, 110… und 99… sind andere Hersteller
        $this->assertNull(Vendors::Find('1.3.6.1.4.1.9.6.1.95.28.5'));
        $this->assertNull(Vendors::Find('1.3.6.1.4.1.110.1'));
        $this->assertNull(Vendors::Find('1.3.6.1.4.1.99.1'));
        $this->assertNull(Vendors::Find(''));
    }

    public function testArubaCx(): void
    {
        $Switch = new SwitchSimulator(12, Vendor: 'Aruba CX');
        $State = $this->Reader($Switch, Vendors::All)->Read();
        $this->assertSame(17, $State['cpu']);
        // Lüfter 2 meldet „unknown“: kein Zustand, die Nummern der übrigen bleiben
        $this->assertSame([1 => 5, 3 => 0, 4 => 1], $State['fans']);
        $this->assertSame(1.7, $State['ports'][7]['poe']);
        $this->assertOnlyBranch(ArubaCxMib::Enterprise, $Switch);
        // Ältere Firmware: nur der Text
        $Switch->Remove(ArubaCxMib::FanStateEnum);
        $this->assertSame([1 => 5, 3 => 0, 4 => 1], $this->Reader($Switch, Vendors::All)->Read()['fans']);
    }

    public function testCisco(): void
    {
        $Switch = new SwitchSimulator(12, Vendor: 'Cisco');
        $State = $this->Reader($Switch, Vendors::All)->Read();
        $this->assertSame(9, $State['cpu']);
        $this->assertSame([1 => 5, 2 => 7, 3 => 1], $State['fans']);
        $this->assertSame(1.7, $State['ports'][7]['poe']);
        $this->assertOnlyBranch(CiscoMib::Enterprise, $Switch);
        // Baureihen ohne CISCO-ENVMON-MIB
        $Switch->Remove(CiscoMib::EnvMonFanState);
        $this->assertSame([1 => 5, 3 => 2], $this->Reader($Switch, Vendors::All)->Read()['fans']);
    }

    public function testMikroTik(): void
    {
        $Switch = new SwitchSimulator(12, Vendor: 'MikroTik');
        $State = $this->Reader($Switch)->Read();
        $this->assertArrayNotHasKey('poeEnable', $State['ports'][1]);
        $State = $this->Reader($Switch, Vendors::All)->Read();
        $Poe = fn (int $Port) => array_intersect_key($State['ports'][$Port], array_flip(['poe', 'poeEnable', 'poeState', 'poeIndex']));
        $this->assertSame(['poeEnable' => true, 'poeState' => 3, 'poe' => 12.4], $Poe(1));
        $this->assertSame(['poeEnable' => true, 'poeState' => 2, 'poe' => 0.0], $Poe(2));
        $this->assertSame(['poeEnable' => false, 'poeState' => 1, 'poe' => 0.0], $Poe(3));
        $this->assertSame(['poeEnable' => true, 'poeState' => 4, 'poe' => 0.0], $Poe(4));
        $this->assertSame([], $Poe(5));
        $this->assertArrayNotHasKey('fans', $State);
        $this->assertOnlyBranch(MikroTikMib::Enterprise, $Switch);
    }

    public function testTestDataIsAnonymous(): void
    {
        $Switch = new SwitchSimulator();
        $Switch->Set(Mib::SysDescr, BER::OctetString, "Linux B\xFCro-Switch 5.10, 00:11:22:33:44:55, 192.168.1.7, V16.2.0.10");
        $Switch->Set(Mib::IfName . '.2', BER::OctetString, 'ether2-Kinderzimmer');
        $Switch->Set(Mib::IfName . '.3', BER::OctetString, 'GigabitEthernet1/0/3');
        $Data = (new TestData($this->Client($Switch)))->Collect(Vendors::All);
        $Text = (string) json_encode($Data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['Büro', 'Keller', 'SwitchOG', 'Port-Name', 'Kinderzimmer', '00:11', '192.168', SwitchSimulator::Read, SwitchSimulator::Write] as $Private) {
            $this->assertStringNotContainsString($Private, $Text);
        }
        $this->assertSame('Linux *** 5.10, ***, ***, V16.2.0.10', $Data['system'][Mib::SysDescr]);
        $this->assertSame('GigabitEthernet1/0/3', $Data['interfaces'][Mib::IfName][3]);
        $this->assertSame('***(8)', $Data['interfaces'][Mib::IfAlias][11]);
        $this->assertSame(3650, $Data['manufacturerValues'][HpMib::HpicfPoePethPsePortActualPower]['1.11']);
        // Adresstabellen werden nicht abgefragt
        foreach ($Switch->RequestedOIDs() as $OID) {
            foreach ([Mib::Dot1dTpFdbPort, Mib::Dot1qTpFdbPort, Mib::IpNetToMediaPhysAddress, Mib::IpNetToPhysicalPhysAddress] as $Table) {
                $this->assertStringStartsNotWith($Table, $OID);
            }
        }
        $this->assertSame([], array_filter(array_column($Switch->Requests, 0), fn ($Type) => $Type === PDU::Set));
    }

    public function testTestDataKeepsVendorOptionAndErrors(): void
    {
        $Switch = new SwitchSimulator(8);
        $Switch->SilentColumn = Mib::IfMauType;
        $Data = (new TestData($this->Client($Switch)))->Collect([]);
        $this->assertNull($Data['manufacturer']);
        $this->assertArrayNotHasKey('manufacturerValues', $Data);
        $this->assertArrayHasKey('error', $Data['connectors']);
        $this->assertCount(8, $Data['poePorts'][Mib::PethPsePortAdminEnable]);
        $this->assertSame([], array_filter($Switch->RequestedOIDs(), fn ($OID) => str_starts_with($OID, '1.3.6.1.4.1.')));
        $Switch->Silent = true;
        $this->expectException(TimeoutException::class);
        (new TestData($this->Client($Switch)))->Collect([]);
    }

    public function testInterfaceNames(): void
    {
        foreach (['1', 'A1', '1/1/1', 'ether1', 'sfp-sfpplus1', 'Trk1', 'Gi1/0/1', 'TenGigabitEthernet1/1/1', 'vlan200', 'lo0'] as $Name) {
            $this->assertTrue(TestData::IsInterfaceName($Name), $Name);
        }
        foreach (['Keller', 'ether1-Tim', 'vlan10 Gäste', 'Buero1', 'bridge-Familie'] as $Name) {
            $this->assertFalse(TestData::IsInterfaceName($Name), $Name);
        }
    }

    public function testSwitchWithoutOptionalTables(): void
    {
        $Switch = new SwitchSimulator(8, false);
        foreach (['1.3.6.1.2.1.105', '1.3.6.1.2.1.26', '1.3.6.1.2.1.10', '1.3.6.1.2.1.17'] as $Prefix) {
            $Switch->Remove($Prefix);
        }
        $State = $this->Reader($Switch)->Read();
        $this->assertCount(8, $State['ports']);
        $this->assertArrayNotHasKey('poeUsed', $State);
        $this->assertNull($State['ports'][1]['phys']);
        $this->assertNull($State['ports'][1]['duplex']);
        $this->assertSame([], $this->Reader($Switch)->FindOwnPorts($State['ports']));
    }

    public function testSilentOptionalTableDoesNotStopTheQuery(): void
    {
        $Switch = new SwitchSimulator(8);
        $Switch->SilentColumn = Mib::IfMauType;
        $State = $this->Reader($Switch)->Read();
        $this->assertNull($State['ports'][1]['phys']);
        $this->assertSame(370, $State['poeTotal']);
    }

    public function testPortNumbers(): void
    {
        // ifIndex 10101 ff.: Nummer aus ifName, sonst aus der Brücke, sonst ifIndex
        $Build = function (array $Names, array $Base): array
        {
            $Switch = new SwitchSimulator(0, false);
            foreach ($Names as $Index => $Name) {
                $Switch->Set(Mib::IfType . '.' . $Index, BER::Integer, 6);
                $Switch->Set(Mib::IfName . '.' . $Index, BER::OctetString, $Name);
            }
            foreach ($Base as $Port => $Index) {
                $Switch->Set(Mib::Dot1dBasePortIfIndex . '.' . $Port, BER::Integer, $Index);
            }
            return array_column($this->Reader($Switch)->Read()['ports'], 'index', null) === [] ? [] : array_map(fn ($Port) => $Port['index'], $this->Reader($Switch)->Read()['ports']);
        };
        $this->assertSame([1 => 10101, 2 => 10102], $Build([10101 => 'Gi0/1', 10102 => 'Gi0/2'], []));
        $this->assertSame([1 => 10101, 2 => 10201], $Build([10101 => 'Gi0/1', 10201 => 'Te0/1'], [1 => 10101, 2 => 10201]));
        // Zuordnung der Brücke unvollständig (Bündelung): ifIndex
        $this->assertSame([10101 => 10101, 10201 => 10201], $Build([10101 => 'Gi0/1', 10201 => 'Te0/1'], [1 => 10101]));
    }

    public function testFindOwnPorts(): void
    {
        $Switch = new SwitchSimulator(OwnPort: 39);
        $Ports = $this->Reader($Switch)->Read()['ports'];
        $this->assertSame([39], $this->Reader($Switch)->FindOwnPorts($Ports));
        // Bündelung: alle Mitglieder
        $Switch = new SwitchSimulator(OwnPort: 60);
        $Switch->Set(Mib::Dot1dBasePortIfIndex . '.60', BER::Integer, 290);
        $Switch->Set(Mib::IfStackStatus . '.290.5', BER::Integer, 1);
        $Switch->Set(Mib::IfStackStatus . '.290.6', BER::Integer, 1);
        $this->assertSame([5, 6], $this->Reader($Switch)->FindOwnPorts($Ports));
        // Adresse unbekannt (z. B. hinter NAT)
        $this->assertSame([], $this->Reader($Switch, [], '10.9.9.9')->FindOwnPorts($Ports));
        // IPv6
        $Switch = new SwitchSimulator();
        $Switch->Set(Mib::IpNetToPhysicalPhysAddress . '.200.2.16.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.5', BER::OctetString, "\x02\x00\x00\x00\x00\x99");
        $this->assertSame([11], $this->Reader($Switch, [], '2001:db8::5')->FindOwnPorts($Ports));
    }

    public function testSetReadsBack(): void
    {
        $Switch = new SwitchSimulator();
        $Reader = $this->Reader($Switch);
        $Ports = $Reader->Read()['ports'];
        $Switch->Requests = [];
        $this->assertFalse($Reader->SetPortEnabled($Ports[5], false));
        $this->assertSame([[PDU::Set, [Mib::IfAdminStatus . '.5']], [PDU::Get, [Mib::IfAdminStatus . '.5']]], $Switch->Requests);
        $this->assertTrue($Reader->SetPortPoe($Ports[20], true));
        $this->assertSame(1, $Switch->Values[Mib::PethPsePortAdminEnable . '.1.20'][1]);
    }

    public function testSetWithoutAnswerIsNotRepeated(): void
    {
        $Switch = new SwitchSimulator();
        $Reader = $this->Reader($Switch);
        $Ports = $Reader->Read()['ports'];
        $Switch->Requests = [];
        $Switch->SilentSet = true;
        $this->assertFalse($Reader->SetPortEnabled($Ports[5], false));
        $this->assertCount(1, array_filter($Switch->Requests, fn ($Request) => $Request[0] === PDU::Set));

        // Falsche Schreib-Community: keine Antwort, Zustand unverändert
        $Client = new Client(new SimulatorTransport($Switch), new CommunityV2c(SwitchSimulator::Read), new CommunityV2c('wrong'));
        $this->expectException(NoWriteResponseException::class);
        (new SwitchReader($Client, fn () => null))->SetPortEnabled($Ports[6], false);
    }

    public function testErrorOnSet(): void
    {
        $Switch = new SwitchSimulator();
        $Switch->SetError = 17;
        $this->expectException(ErrorStatusException::class);
        $this->expectExceptionMessage('notWritable');
        $this->Reader($Switch)->SetPortEnabled(['index' => 5], false);
    }

    public function testRates(): void
    {
        $Ports = fn (int $In, int $Out) => [1 => ['in' => $In, 'out' => $Out]];
        $Last = ['uptime' => 1000, 'octets' => [1 => [1000, 2000]]];
        // 7,5 MB in 60 s = 1 Mbit/s
        $this->assertSame([1 => ['rx' => 1.0, 'tx' => 2.0]], SwitchReader::Rates(['uptime' => 7000, 'ports' => $Ports(7501000, 15002000)], $Last));
        // erster Durchlauf, Neustart, zurückgesetzter Zähler, fehlender Zähler
        $this->assertSame([], SwitchReader::Rates(['uptime' => 7000, 'ports' => $Ports(5, 5)], []));
        $this->assertSame([], SwitchReader::Rates(['uptime' => 500, 'ports' => $Ports(7501000, 15002000)], $Last));
        $this->assertSame([], SwitchReader::Rates(['uptime' => 7000, 'ports' => $Ports(5, 15002000)], $Last));
        $this->assertSame([], SwitchReader::Rates(['uptime' => 7000, 'ports' => [1 => ['in' => null, 'out' => 1]]], $Last));
    }

    public function testParsePortsAndText(): void
    {
        $this->assertSame([11, 39, 50, 6], SwitchReader::ParsePorts('11, 39;50 6, 11'));
        $this->assertSame([], SwitchReader::ParsePorts(''));
        $this->assertSame('Büro', SwitchReader::Text("B\xFCro\x00"));
        $this->assertSame('Büro', SwitchReader::Text('Büro'));
    }

    public function testNoCommunityInLogOrDump(): void
    {
        $Switch = new SwitchSimulator();
        $this->Reader($Switch, Vendors::All)->Read();
        $Switch->Silent = true;
        try {
            $this->Reader($Switch)->SetPortEnabled(['index' => 5], false);
        } catch (SNMPException $Error) {
            $this->Log[] = (string) $Error;
        }
        $this->Log[] = print_r(new CommunityV2c(SwitchSimulator::Write), true);
        foreach ($this->Log as $Line) {
            $this->assertStringNotContainsString(SwitchSimulator::Read, $Line);
            $this->assertStringNotContainsString(SwitchSimulator::Write, $Line);
        }
        $this->assertGreaterThan(20, count($this->Log));
    }

    private function assertOnlyBranch(string $Enterprise, SwitchSimulator $Switch): void
    {
        $OIDs = array_filter($Switch->RequestedOIDs(), fn ($OID) => str_starts_with($OID, '1.3.6.1.4.1.'));
        $this->assertNotSame([], $OIDs);
        foreach ($OIDs as $OID) {
            $this->assertStringStartsWith($Enterprise, $OID);
        }
    }

    private function Client(SwitchSimulator $Switch, string $Address = '127.0.0.1'): Client
    {
        return new Client(
            new SimulatorTransport($Switch, $Address),
            new CommunityV2c(SwitchSimulator::Read),
            new CommunityV2c(SwitchSimulator::Write),
            function (string $Text): void
            {
                $this->Log[] = $Text;
            }
        );
    }

    private function Reader(SwitchSimulator $Switch, array $Vendors = [], string $Address = '127.0.0.1'): SwitchReader
    {
        return new SwitchReader($this->Client($Switch, $Address), function (string $Name, string $Text): void
        {
            $this->Log[] = $Name . ': ' . $Text;
        }, $Vendors);
    }
}
