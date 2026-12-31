<?php

declare(strict_types=1);

use NetworkSwitch\Definition;
use NetworkSwitch\Device\HpMib;
use NetworkSwitch\Device\Mib;
use NetworkSwitch\PortName;
use NetworkSwitch\Property;
use NetworkSwitch\Variables;
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/SwitchSimulator.php';
require_once __DIR__ . '/../libs/SwitchVariables.php';
require_once __DIR__ . '/PresentationSchema.php';

/**
 * Zustand der Replikation; die Test-Stubs kennen diese Funktionen nicht.
 */
class ReplicationState
{
    public static bool $Active = false;
    public static bool $Failover = false;
}

if (!function_exists('IPS_IsReplicationActive')) {
    function IPS_IsReplicationActive(): bool
    {
        return ReplicationState::$Active;
    }
    function IPS_GetReplicationMode(): int
    {
        return 1;
    }
    function IPS_IsReplicationFailoverActive(): bool
    {
        return ReplicationState::$Failover;
    }
}

// Die Test-Stubs formatieren nur alte Profile und Aufzählungen; die Kachel (Namensraum NetworkSwitch) nutzt daher diesen Ersatz.
eval('namespace NetworkSwitch { function GetValueFormatted(int $ID): string { return (string) json_encode(\GetValue($ID)); } }');

/**
 * Tests der Instanz mit den Symcon-Stubs gegen den nachgebildeten Switch als eigenen UDP-Prozess auf 127.0.0.1.
 */
class ModuleTest extends TestCase
{
    private const ModuleID = '{30B6FE3E-A436-28B5-C641-7E7A8AF8DE57}';

    private mixed $Process = null;
    private int $Port = 0;
    private string $LogFile = '';

    public function setUp(): void
    {
        ReplicationState::$Active = false;
        ReplicationState::$Failover = false;
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        parent::setUp();
    }

    public function tearDown(): void
    {
        $this->StopSwitch();
        parent::tearDown();
    }

    public function testVariablesAndTile(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance();
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($ID)['InstanceStatus']);
        // Ohne Optionen nur die Werte des ganzen Switches
        $this->assertEqualsCanonicalizing(
            [Variables::Reachable, Variables::RunningSince, Variables::SystemName, Variables::Firmware, Variables::PortsUp, Variables::PoePower, Variables::PoeTotal],
            $this->Idents($ID)
        );
        $this->assertSame('Büro-Switch', $this->Value($ID, Variables::SystemName));
        $this->assertSame(87, $this->Value($ID, Variables::PoePower));
        // Kachel zeigt trotzdem alles
        $Data = $this->TileData($ID);
        $this->assertCount(52, $Data['ports']);
        $this->assertSame('SwitchOG', $Data['ports'][10]['name']);
        $this->assertTrue($Data['ports'][10]['protected']);
        $this->assertFalse($Data['ports'][9]['protected']);
        $this->assertFalse($Data['ports'][9]['enable']['action']);
        $this->assertNull($Data['cpu']);
        $this->assertNull($Data['ports'][10]['poe']);
        // Ohne Option keine Anfrage in Herstellerzweige, nur Lesezugriffe
        $Log = (string) file_get_contents($this->LogFile);
        $this->assertStringNotContainsString('1.3.6.1.4.1.', $Log);
        $this->assertDoesNotMatchRegularExpression('/^A3 /m', $Log);
        // Wertebereich der Ausgabe an die Kachel bleibt klein
        $this->assertLessThan(60000, strlen(json_encode($Data)));
    }

    public function testPortOptions(): void
    {
        $this->StartSwitch();
        $Options = array_fill_keys(array_keys(Property::PortOptions), true);
        $ID = $this->CreateInstance([Property::VendorValues => true] + $Options);
        $this->assertSame(12, $this->Value($ID, Variables::CpuUtil));
        $this->assertSame(0, $this->Value($ID, 'Fan2'));
        $this->assertSame(3.7, $this->Value($ID, 'Port11Poe'));
        $this->assertSame(7, $this->Value($ID, 'Port7Errors'));
        $this->assertFalse($this->Value($ID, 'Port12Enable'));
        // Raten erst ab der zweiten Abfrage, PoE nur an Ports mit PoE
        $this->assertNotContains('Port11Rx', $this->Idents($ID));
        $this->assertNotContains('Port49PoeEnable', $this->Idents($ID));
        usleep(50000);
        $this->assertTrue(NETSW_Update($ID));
        $this->assertSame(0.0, $this->Value($ID, 'Port11Rx'));
        $Link = IPS_GetObjectIDByIdent('Port11Link', $ID);
        $this->assertMatchesRegularExpression('/^SwitchOG \S+$/', IPS_GetName($Link));
        $this->assertCount(1, $this->TileData($ID)['fans']);

        // Name gehört dem Nutzer
        IPS_SetName($Link, 'Mein Name');
        IPS_ApplyChanges($ID);
        $this->assertSame('Mein Name', IPS_GetName($Link));

        // Abgewählt: nur die eigenen Variablen dieser Option verschwinden
        IPS_SetProperty($ID, Property::PortTraffic, false);
        IPS_SetProperty($ID, Property::VendorValues, false);
        IPS_ApplyChanges($ID);
        $Idents = $this->Idents($ID);
        foreach (['Port11Rx', 'Port11Tx', 'Port11Poe', 'CpuUtil', 'Fan1'] as $Ident) {
            $this->assertNotContains($Ident, $Idents);
        }
        foreach (['Port11Link', 'Port11PoeEnable', 'Port11Enable', 'PoePower'] as $Ident) {
            $this->assertContains($Ident, $Idents);
        }
    }

    public function testRenameVariables(): void
    {
        $this->StartSwitch(['Ports' => 12]);
        $ID = $this->CreateInstance(array_fill_keys(array_keys(Property::PortOptions), true));
        $Names = ['Port11Link' => 'Alt', 'Port11Enable' => 'Kamera', 'Port11PoeEnable' => 'Kamera PoE', 'Port2Link' => 'Kamera Garten', 'Port2Enable' => 'Garten'];
        $Read = fn () => array_map(fn ($Ident) => IPS_GetName(IPS_GetObjectIDByIdent($Ident, $ID)), array_combine(array_keys($Names), array_keys($Names)));
        $Default = $Read();
        // Mit Portname heißt die Variable wie der Port, ohne Portname steht dort „Port“ mit der Nummer
        $this->assertSame('SwitchOG', $Default['Port11Enable']);
        $this->assertSame('SwitchOG PoE', $Default['Port11PoeEnable']);
        $this->assertStringStartsWith('SwitchOG ', $Default['Port11Link']);
        $this->assertStringStartsWith('Port 2 ', $Default['Port2Link']);
        $this->assertSame('Port 2', $Default['Port2Enable']);
        foreach (IPS_GetChildrenIDs($ID) as $ChildID) {
            if (str_starts_with(IPS_GetObject($ChildID)['ObjectIdent'], 'Port11')) {
                $this->assertStringStartsWith('SwitchOG', IPS_GetName($ChildID));
            }
        }
        foreach ($Names as $Ident => $Name) {
            IPS_SetName(IPS_GetObjectIDByIdent($Ident, $ID), $Name);
        }
        // Standard: aus, das Modul ändert keinen Namen
        NETSW_Update($ID);
        $this->assertSame($Names, $Read());
        IPS_SetProperty($ID, Property::RenameVariables, true);
        IPS_ApplyChanges($ID);
        // Eingeschaltet folgen alle Port-Variablen dem Portnamen, auch selbst benannte
        $this->assertSame($Default, $Read());
        // Geänderter Aufbau gilt auch für vorhandene Variablen
        IPS_SetProperty($ID, Property::NamePrefix, 'OG: ');
        IPS_SetProperty($ID, Property::NameNumber, true);
        IPS_ApplyChanges($ID);
        $this->assertSame('OG: 11 SwitchOG PoE', $Read()['Port11PoeEnable']);
        $this->assertSame('OG: Port 2', $Read()['Port2Enable']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('NameCases')]
    public function testRenamePattern(array $Options, array $Expected): void
    {
        $Options += Property::NameOptions;
        $Names = [];
        foreach (['Kamera', ''] as $PortName) {
            foreach (['Port %s aktiv' => true, 'Port %s PoE' => false] as $Label => $IsActive) {
                $Names[] = PortName::Build($Label, $IsActive, 7, $PortName, $Options);
            }
        }
        $this->assertSame($Expected, $Names);
    }

    public static function NameCases(): array
    {
        return [
            'Standard'       => [[], ['Kamera', 'Kamera PoE', 'Port 7', 'Port 7 PoE']],
            'Nummer'         => [[Property::NameNumber => true], ['7 Kamera', '7 Kamera PoE', 'Port 7', 'Port 7 PoE']],
            'Präfix Port'    => [[Property::NamePrefix => 'Port ', Property::NameNumber => true], ['Port 7 Kamera', 'Port 7 Kamera PoE', 'Port 7', 'Port 7 PoE']],
            'mit aktiv'      => [[Property::NameOmitActive => false], ['Kamera aktiv', 'Kamera PoE', 'Port 7 aktiv', 'Port 7 PoE']],
            'ohne Typ'       => [[Property::NameType => false, Property::NameOmitActive => false], ['Kamera', 'Kamera', 'Port 7 aktiv', 'Port 7 PoE']],
            'Suffix'         => [[Property::NameSuffix => ' (OG)'], ['Kamera (OG)', 'Kamera PoE (OG)', 'Port 7 (OG)', 'Port 7 PoE (OG)']],
            'Leerzeichen'    => [[Property::NamePrefix => ' OG ', Property::NameSuffix => ' '], ['OG Kamera', 'OG Kamera PoE', 'OG Port 7', 'OG Port 7 PoE']]
        ];
    }

    public function testSwitching(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance([Property::PortSwitch => true, Property::PortPoeSwitch => true, Property::ProtectedPorts => '5, 6']);
        $this->assertTrue(NETSW_SetPortEnabled($ID, 7, false));
        $this->assertFalse($this->Value($ID, 'Port7Enable'));
        $this->assertFalse($this->TileData($ID)['ports'][6]['link']);
        $this->assertTrue(NETSW_SetPortEnabled($ID, 7, true));
        $this->assertTrue($this->Value($ID, 'Port7Enable'));
        $this->assertTrue(NETSW_SetPortPoe($ID, 7, false));
        $this->assertFalse($this->Value($ID, 'Port7PoeEnable'));

        // Bedienung über die Variable und über die Kachel
        RequestAction(IPS_GetObjectIDByIdent('Port7PoeEnable', $ID), true);
        $this->assertTrue($this->Value($ID, 'Port7PoeEnable'));
        $this->assertSame('', $this->Printed(fn () => IPS_RequestAction($ID, 'TileVariable', json_encode(['ident' => 'Port8Enable', 'value' => false]))));
        $this->assertFalse($this->Value($ID, 'Port8Enable'));

        // Geschützt: eingetragene Ports und der erkannte Port 11, auch PoE und Neustart; nichts wird gesendet
        $Sets = $this->CountSets();
        foreach ([5, 6, 11] as $Port) {
            foreach ([fn () => NETSW_SetPortEnabled($ID, $Port, false), fn () => NETSW_SetPortPoe($ID, $Port, false), fn () => NETSW_RecoverPoe($ID, $Port)] as $Call) {
                $this->assertStringContainsString((string) $Port, $this->Printed($Call));
            }
            $this->assertNotSame('', $this->Printed(fn () => IPS_RequestAction($ID, 'TileVariable', json_encode(['ident' => 'Port' . $Port . 'Enable', 'value' => false]))));
        }
        $this->assertNotSame('', $this->Printed(fn () => NETSW_SetPortEnabled($ID, 99, false)));
        $this->assertNotSame('', $this->Printed(fn () => NETSW_SetPortPoe($ID, 49, false)));
        $this->assertSame($Sets, $this->CountSets());
        // Einschalten ist erlaubt
        $this->assertTrue(NETSW_SetPortEnabled($ID, 5, true));
    }

    public function testRecoverPoe(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance();
        $this->assertTrue(NETSW_RecoverPoe($ID, 7));
        $this->assertSame(2, $this->CountSets());
        // Ausgeschaltetes PoE bleibt aus
        $this->assertNotSame('', $this->Printed(fn () => NETSW_RecoverPoe($ID, 20)));
        $this->assertSame(2, $this->CountSets());
    }

    public function testWithoutWriteCommunity(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance([Property::WriteCommunity => '', Property::PortSwitch => true]);
        $this->assertFalse(HasAction(IPS_GetObjectIDByIdent('Port7Enable', $ID)));
        $this->assertFalse($this->TileData($ID)['ports'][6]['recover']);
        $this->assertNotSame('', $this->Printed(fn () => NETSW_SetPortEnabled($ID, 7, false)));
        $this->assertSame(0, $this->CountSets());
        // Schreib-Community nachgetragen: Aktion kommt dazu
        IPS_SetProperty($ID, Property::WriteCommunity, SwitchSimulator::Write);
        IPS_ApplyChanges($ID);
        $this->assertTrue(HasAction(IPS_GetObjectIDByIdent('Port7Enable', $ID)));
    }

    public function testWrongWriteCommunityAndRejectedSet(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance([Property::WriteCommunity => 'wrong']);
        $Text = $this->Printed(fn () => NETSW_SetPortEnabled($ID, 7, false));
        $this->assertNotSame('', $Text);
        $this->assertStringNotContainsString('wrong', $Text);
        $this->StopSwitch();

        $this->StartSwitch(['SetError' => 17]);
        $ID = $this->CreateInstance();
        $this->assertStringContainsString('notWritable', $this->Printed(fn () => NETSW_SetPortEnabled($ID, 7, false)));
    }

    public function testUnreachable(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance();
        $this->StopSwitch();
        $Text = $this->Printed(fn () => NETSW_Update($ID));
        $this->assertNotSame('', $Text);
        $this->assertSame(201, IPS_GetInstance($ID)['InstanceStatus']);
        $this->assertFalse($this->Value($ID, Variables::Reachable));
        // Jede weitere Abfrage meldet wieder
        $this->assertNotSame('', $this->Printed(fn () => NETSW_Update($ID)));
        // Geräte-Instanzen verbindet Symcon nicht neu: Der Timer läuft weiter und holt die Instanz zurück
        $Intf = IPS\InstanceManager::getInstanceInterface($ID);
        $this->assertSame(60000, (new ReflectionMethod($Intf, 'GetTimerInterval'))->invoke($Intf, 'Update'));
        $this->StartSwitch([], $this->Port);
        $this->assertTrue(NETSW_Update($ID));
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($ID)['InstanceStatus']);
        $this->assertTrue($this->Value($ID, Variables::Reachable));
    }

    public function testStandbySendsNothing(): void
    {
        $this->StartSwitch();
        ReplicationState::$Active = true;
        $ID = $this->CreateInstance();
        $this->assertSame(106, IPS_GetInstance($ID)['InstanceStatus']);
        foreach ([fn () => NETSW_Update($ID), fn () => NETSW_SetPortEnabled($ID, 7, false), fn () => NETSW_SetPortPoe($ID, 7, false), fn () => NETSW_RecoverPoe($ID, 7)] as $Call) {
            $this->assertNotSame('', $this->Printed($Call));
        }
        $this->assertSame('', (string) @file_get_contents($this->LogFile));
        // Ohne Host bleibt eine Instanz auch im StandBy inaktiv
        $this->assertSame(IS_INACTIVE, IPS_GetInstance(IPS_CreateInstance(self::ModuleID))['InstanceStatus']);
        // Failover: Slave vertritt den Master
        ReplicationState::$Failover = true;
        IPS_ApplyChanges($ID);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($ID)['InstanceStatus']);
    }

    public function testStatusBusy(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance();
        $this->assertTrue(IPS_SemaphoreEnter('NETSW.' . $ID, 1));
        try {
            $this->assertStringContainsString('busy', $this->Printed(fn () => $this->assertFalse(NETSW_Update($ID))));
        } finally {
            IPS_SemaphoreLeave('NETSW.' . $ID);
        }
        $this->assertTrue(NETSW_Update($ID));
    }

    public function testStatusWithoutConfiguration(): void
    {
        $ID = IPS_CreateInstance(self::ModuleID);
        $this->assertSame(IS_INACTIVE, IPS_GetInstance($ID)['InstanceStatus']);
        IPS_SetProperty($ID, Property::Host, '127.0.0.1');
        IPS_ApplyChanges($ID);
        $this->assertSame(202, IPS_GetInstance($ID)['InstanceStatus']);
        $this->assertNotSame('', $this->Printed(fn () => NETSW_Update($ID)));
    }

    public function testForm(): void
    {
        $this->StartSwitch(['Hp' => false]);
        $ID = $this->CreateInstance([Property::VendorValues => true]);
        $Elements = array_column(json_decode(IPS_GetConfigurationForm($ID), true)['elements'], null, 'name');
        $this->assertStringContainsString('11', $Elements['OwnPortInfo']['caption']);
        $this->assertTrue($Elements['VendorInfo']['visible']);
        // Zusätzliche Statusvariablen: Panel beim Öffnen ausgeklappt, Hinweis zum Löschen am Ende
        $this->assertTrue($Elements['VariablePanel']['expanded']);
        $Items = array_column(array_filter($Elements['VariablePanel']['items'], static fn (array $Item): bool => isset($Item['name'])), null, 'name');
        $this->assertSame(['PortSpeed', 'PortPoe', 'PortTraffic', 'PortSwitch', 'PortPoeSwitch', 'PortErrors'], array_keys($Items));
        $this->assertSame(['PortErrors'], array_keys(array_filter($Items, static fn (array $Item): bool => ($Item['visible'] ?? true) === false)));
        $this->assertSame('Label', $Elements['VariablePanel']['items'][array_key_last($Elements['VariablePanel']['items'])]['type']);
        // Panel am Ende: jede Einstellung hat ein Feld, jede Änderung aktualisiert das Beispiel mit allen Werten
        $this->assertSame('NamePanel', array_key_last($Elements));
        $Items = array_column($Elements['NamePanel']['items'], null, 'name');
        $Lines = explode("\n", $Items['NamePreview']['caption']);
        $this->assertCount(9, $Lines);
        $this->assertStringEndsWith(' PoE“', $Lines[2]);
        $this->assertSame('„Port 8“', $Lines[6]);
        foreach (array_keys(Property::NameOptions) as $Option) {
            foreach (array_keys(Property::NameOptions) as $Used) {
                $this->assertStringContainsString("'" . $Used . "' => \$" . $Used, $Items[$Option]['onChange']);
            }
        }
        $this->assertSame('', $this->Printed(fn () => IPS_RequestAction($ID, 'NamePreview', json_encode([Property::NamePrefix => 'OG: ']))));
        $this->assertStringContainsString('1.3.6.1.4.1.4526.100.4.1', $Elements['VendorInfo']['caption']);
        $this->assertStringNotContainsString(HpMib::Enterprise, (string) file_get_contents($this->LogFile));
    }

    public function testCollectTestData(): void
    {
        $this->StartSwitch(['Ports' => 12]);
        $ID = $this->CreateInstance();
        $Read = function () use ($ID): array
        {
            $Url = NETSW_CollectTestData($ID);
            $this->assertStringStartsWith('data:application/json;base64,', $Url);
            return json_decode(base64_decode(substr($Url, 29)), true, 512, JSON_THROW_ON_ERROR);
        };
        $Data = $Read();
        $this->assertFalse($Data['manufacturerOption']);
        $this->assertArrayNotHasKey('manufacturerValues', $Data);
        $this->assertSame([11], $Data['ownPorts']);
        $this->assertStringNotContainsString(HpMib::Enterprise, (string) file_get_contents($this->LogFile));
        IPS_SetProperty($ID, Property::VendorValues, true);
        IPS_ApplyChanges($ID);
        $this->assertSame('HP/Aruba', $Read()['manufacturer']);
        $this->assertSame(0, $this->CountSets());
        // Im StandBy keine Anfrage
        ReplicationState::$Active = true;
        $Before = filesize($this->LogFile);
        $this->assertNotSame('', $this->Printed(fn () => $this->assertFalse(NETSW_CollectTestData($ID))));
        clearstatcache();
        $this->assertSame($Before, filesize($this->LogFile));
    }

    public function testMikroTikPoeIsReadOnly(): void
    {
        $this->StartSwitch(['Ports' => 12, 'Vendor' => 'MikroTik']);
        $ID = $this->CreateInstance([Property::VendorValues => true, 'PortPoeSwitch' => true, 'PortSwitch' => true, 'PortPoe' => true]);
        $this->assertSame(12.4, $this->Value($ID, 'Port1Poe'));
        $this->assertTrue($this->Value($ID, 'Port1PoeEnable'));
        $this->assertFalse(HasAction(IPS_GetObjectIDByIdent('Port1PoeEnable', $ID)));
        $this->assertTrue(HasAction(IPS_GetObjectIDByIdent('Port1Enable', $ID)));
        $this->assertNotSame('', $this->Printed(fn () => NETSW_SetPortPoe($ID, 1, false)));
        $this->assertSame(0, $this->CountSets());
    }

    public function testCpuVariableSurvivesWithoutVendorValues(): void
    {
        $this->StartSwitch(['Ports' => 4, 'StandardCpu' => true]);
        $ID = $this->CreateInstance([Property::VendorValues => true]);
        $Elements = array_column(json_decode(IPS_GetConfigurationForm($ID), true)['elements'], null, 'name');
        $this->assertStringContainsString('HP/Aruba', $Elements['VendorInfo']['caption']);
        $this->assertSame(12, $this->Value($ID, Variables::CpuUtil));
        $VariableID = IPS_GetObjectIDByIdent(Variables::CpuUtil, $ID);
        IPS_SetProperty($ID, Property::VendorValues, false);
        IPS_ApplyChanges($ID);
        $this->assertSame($VariableID, IPS_GetObjectIDByIdent(Variables::CpuUtil, $ID));
        $this->assertSame(31, $this->Value($ID, Variables::CpuUtil));
        $this->assertNotContains('Fan1', $this->Idents($ID));
    }

    public function testNoCommunityInDebug(): void
    {
        $this->StartSwitch();
        $ID = $this->CreateInstance();
        IPS_EnableDebug($ID, 600);
        NETSW_Update($ID);
        NETSW_SetPortEnabled($ID, 7, false);
        $this->StopSwitch();
        $Text = $this->Printed(fn () => NETSW_Update($ID));
        $Debug = print_r(IPS\DebugServer::getDebugMessages($ID), true) . $Text . $this->Tile($ID);
        $this->assertStringContainsString(Mib::IfOperStatus, $Debug);
        foreach ([SwitchSimulator::Read, SwitchSimulator::Write] as $Community) {
            $this->assertStringNotContainsString($Community, $Debug);
            $this->assertStringNotContainsString(bin2hex($Community), strtolower($Debug));
        }
    }

    public function testPresentations(): void
    {
        $Positions = [];
        foreach (Variables::Definitions as $Ident => $Definition) {
            PresentationSchema::Check($this, $Ident, $Definition[Definition::Type], $Definition[Definition::Presentation]);
            if (isset($Definition[Definition::ReadOnly])) {
                PresentationSchema::Check($this, $Ident, $Definition[Definition::Type], $Definition[Definition::ReadOnly]);
            }
            $Positions[] = $Definition[Definition::Position];
        }
        $this->assertSame($Positions, array_unique($Positions));
    }

    public function testRegisteredPresentationsHaveNoReferences(): void
    {
        $this->StartSwitch(['Ports' => 4]);
        $ID = $this->CreateInstance([Property::VendorValues => true]);
        $Method = new ReflectionMethod(NetworkSwitch::class, 'TranslatePresentation');
        foreach (Variables::Definitions as $Definition) {
            ob_start();
            debug_zval_dump($Method->invoke(IPS\InstanceManager::getInstanceInterface($ID), $Definition[Definition::Presentation]));
            $this->assertStringNotContainsString('reference', (string) ob_get_clean());
        }
    }

    public function testEveryTextIsTranslated(): void
    {
        $Module = __DIR__ . '/../Network Switch/';
        $Locale = json_decode((string) file_get_contents($Module . 'locale.json'), true)['translations']['de'];
        $Texts = [json_decode((string) file_get_contents($Module . 'module.json'), true)['name'], 'Cancel', 'OK', 'Close'];
        $Source = (string) file_get_contents($Module . 'module.php');
        preg_match_all("/Translate\\('((?:[^'\\\\]|\\\\.)*)'\\)/", $Source . file_get_contents(__DIR__ . '/../libs/Tile.php'), $Match);
        array_push($Texts, ...$Match[1]);
        array_push($Texts, ...(new ReflectionClassConstant(NetworkSwitch::class, 'TileTexts'))->getValue());
        $Collect = function (array $Data) use (&$Collect, &$Texts): void
        {
            foreach ($Data as $Key => $Value) {
                if (is_array($Value)) {
                    $Collect($Value);
                } elseif (in_array($Key, ['caption', 'Caption', 'suffix', 'ConstantValue', Definition::Name], true) && is_string($Value) && (trim($Value) !== '')) {
                    $Texts[] = $Value;
                }
            }
        };
        $Collect(json_decode((string) file_get_contents($Module . 'form.json'), true));
        $Collect(Variables::Definitions);
        foreach (array_unique($Texts) as $Text) {
            $this->assertArrayHasKey($Text, $Locale);
        }
        // Umgekehrt keine Übersetzungen ohne Verwendung
        $this->assertSame([], array_values(array_diff(array_keys($Locale), $Texts)));

        // Alle Texte des Kachel-Skripts sind im Modul bekannt
        $Script = file_get_contents(__DIR__ . '/../libs/tile/switch.js') . file_get_contents(__DIR__ . '/../libs/tile/ports.js');
        preg_match_all("/\\bNS\\.[TF]\\('((?:[^'\\\\]|\\\\.)*)'/", $Script, $Match);
        $this->assertNotEmpty($Match[1]);
        $this->assertSame([], array_values(array_diff($Match[1], $Texts)));
    }

    public function testActions(): void
    {
        $Files = glob(__DIR__ . '/../actions/*.json');
        $this->assertCount(3, $Files);
        foreach ($Files as $File) {
            $Action = json_decode((string) file_get_contents($File), true);
            $this->assertSame(['Default', 'TestCommands'], $Action['restrictions']['includeEnvironments']);
            $this->assertSame([self::ModuleID], $Action['restrictions']['moduleID']);
            $this->assertArrayHasKey($Action['caption'], $Action['locale']['de']);
        }
    }

    public function testSourceRules(): void
    {
        foreach (array_merge(glob(__DIR__ . '/../libs/*.php'), [__DIR__ . '/../Network Switch/module.php']) as $File) {
            $Source = (string) file_get_contents($File);
            $this->assertDoesNotMatchRegularExpression('/\bVARIABLE_(PRESENTATION|TEMPLATE)_|[^\'(]INSTANCE_VISUALIZATION_TYPE/', $Source, $File);
            $this->assertStringNotContainsString('@$this->', $Source, $File);
        }
        // color-scheme an der ganzen Seite gibt der Kachel einen deckenden Hintergrund
        $Css = (string) file_get_contents(__DIR__ . '/../libs/tile/tile.css');
        $this->assertDoesNotMatchRegularExpression('/(html|body|:root)[^{}]*\{[^}]*color-scheme/', $Css);
        // Instanz-Funktionen dürfen nicht wie PHP-Funktionen heißen
        foreach ((new ReflectionClass(NetworkSwitch::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $Method) {
            $Name = 'NETSW_' . $Method->getName();
            $this->assertFalse(function_exists($Name) && (new ReflectionFunction($Name))->isInternal());
        }
    }

    /**
     * Startet den nachgebildeten Switch, ohne Angabe auf einem freien Port.
     */
    private function StartSwitch(array $Settings = [], int $Port = 0): void
    {
        $Socket = stream_socket_server('udp://127.0.0.1:' . $Port, $Code, $Error, STREAM_SERVER_BIND);
        $this->Port = (int) substr(strrchr(stream_socket_get_name($Socket, false), ':'), 1);
        fclose($Socket);
        $this->LogFile = (string) tempnam(sys_get_temp_dir(), 'netsw');
        $this->Process = proc_open(
            [PHP_BINARY, __DIR__ . '/SwitchSimulator.php', (string) $this->Port, $this->LogFile, (string) json_encode((object) $Settings)],
            [1 => ['pipe', 'w']],
            $Pipes
        );
        $this->assertSame('ready', trim((string) fgets($Pipes[1])));
    }

    private function StopSwitch(): void
    {
        if ($this->Process !== null) {
            proc_terminate($this->Process);
            proc_close($this->Process);
            $this->Process = null;
            @unlink($this->LogFile);
        }
    }

    private function CreateInstance(array $Properties = []): int
    {
        $ID = IPS_CreateInstance(self::ModuleID);
        IPS_SetConfiguration($ID, json_encode($Properties + [
            Property::Host           => '127.0.0.1',
            Property::Port           => $this->Port,
            Property::ReadCommunity  => SwitchSimulator::Read,
            Property::WriteCommunity => SwitchSimulator::Write
        ]));
        IPS_ApplyChanges($ID);
        return $ID;
    }

    private function Idents(int $ID): array
    {
        return array_map(fn ($Child) => IPS_GetObject($Child)['ObjectIdent'], IPS_GetChildrenIDs($ID));
    }

    private function Value(int $ID, string $Ident): mixed
    {
        return GetValue(IPS_GetObjectIDByIdent($Ident, $ID));
    }

    private function Tile(int $ID): string
    {
        return IPS\InstanceManager::getInstanceInterface($ID)->GetVisualizationTile();
    }

    private function TileData(int $ID): array
    {
        return (new ReflectionMethod(NetworkSwitch::class, 'GetTileData'))->invoke(IPS\InstanceManager::getInstanceInterface($ID));
    }

    private function CountSets(): int
    {
        return preg_match_all('/^A3 /m', (string) file_get_contents($this->LogFile));
    }

    /**
     * Ausgabe (Fehlermeldung) eines Aufrufs.
     */
    private function Printed(Closure $Call): string
    {
        ob_start();
        try {
            $Call();
        } finally {
            $Text = (string) ob_get_clean();
        }
        return $Text;
    }
}
