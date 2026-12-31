<?php

declare(strict_types=1);

eval('declare(strict_types=1);namespace NetworkSwitch\Helper {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace NetworkSwitch\Helper {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace NetworkSwitch\Helper {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/ReplicationHelper.php') . '}');
eval('declare(strict_types=1);namespace NetworkSwitch\Helper {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/VariableHelper.php') . '}');

require_once dirname(__DIR__) . '/libs/SNMP.php';
require_once dirname(__DIR__) . '/libs/SwitchReader.php';
require_once dirname(__DIR__) . '/libs/Vendors.php';
require_once dirname(__DIR__) . '/libs/TestData.php';
require_once dirname(__DIR__) . '/libs/SwitchVariables.php';
require_once dirname(__DIR__) . '/libs/PortName.php';
require_once dirname(__DIR__) . '/libs/Tile.php';

use NetworkSwitch\Definition;
use NetworkSwitch\Device\NoWriteResponseException;
use NetworkSwitch\Device\SwitchReader;
use NetworkSwitch\Device\TestData;
use NetworkSwitch\Device\Vendors;
use NetworkSwitch\PortName;
use NetworkSwitch\Presentation;
use NetworkSwitch\Property;
use NetworkSwitch\SNMP\Client;
use NetworkSwitch\SNMP\CommunityV2c;
use NetworkSwitch\SNMP\ErrorStatusException;
use NetworkSwitch\SNMP\SNMPException;
use NetworkSwitch\SNMP\TimeoutException;
use NetworkSwitch\SNMP\UDPTransport;
use NetworkSwitch\Tile\Action;
use NetworkSwitch\Variables;

/**
 * Geräte-Instanz für einen Netzwerk-Switch (SNMP v2c, Standard-MIBs der RFCs).
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 *
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 * @method int FindIDForIdent(string $Ident)
 *
 * @property array $Ports Portnummer => Stand des Ports (SwitchReader::Read, ergänzt um rx und tx)
 * @property array $Totals Werte des ganzen Switches für die Kachel (poeUsed, poeTotal, fans)
 * @property array $LastOctets Zähler der letzten Abfrage: uptime, octets (Portnummer => [Empfang, Senden])
 * @property string $ObjectID sysObjectID des Switches, leer bis zur ersten Abfrage
 * @property int[] $OwnPorts Ports, hinter denen Symcon hängt (automatisch erkannt)
 * @property int $OwnPortsChecked Zeitpunkt der letzten Erkennung, 0 = noch keine
 */
class NetworkSwitch extends IPSModuleStrict
{
    use \NetworkSwitch\Helper\BufferHelper;
    use \NetworkSwitch\Helper\DebugHelper;
    use \NetworkSwitch\Helper\ReplicationStandby;
    use \NetworkSwitch\Helper\VariableHelper;
    use \NetworkSwitch\Tile;

    /** Beispielzeile im Formular (Feldname und Aktion) */
    private const NamePreview = 'NamePreview';
    private const Timer = 'Update';

    /** Attribut: Die CPU-Auslastung kam zuletzt nur als Wert des Herstellers */
    private const CpuFromVendor = 'CpuFromVendor';

    /** Instanzstatus */
    private const StatusStandby = 106;
    private const StatusUnreachable = 201;
    private const StatusNoCommunity = 202;

    /** Kleinster Abstand der Abfrage in Sekunden */
    private const MinInterval = 10;

    /** Abstand der Erkennung des eigenen Ports in Sekunden */
    private const OwnPortsInterval = 600;

    /** Höchste Wartezeit auf eine andere laufende Anfrage in Millisekunden */
    private const LockWait = 8000;

    /** Texte des Kachel-Skripts (libs/tile/switch.js, libs/tile/ports.js) */
    private const TileTexts = [
        'Speed', 'half duplex', 'Type', 'Combo', 'Receive', 'Transmit', 'Port %d', 'Connected', 'Port active', 'Port inactive',
        'Disable port', 'Enable port', 'Switch PoE off', 'Switch PoE on', 'Protected: connection to Symcon or entered as protected port',
        'Link', 'Disable port %d (%s)? Connected devices lose their connection.', 'Enable port %d (%s)?', 'PoE', 'PoE off', 'Off', 'On',
        'No link', 'Ports up', 'CPU', 'No port data yet', 'Switch PoE off at port %d (%s)?', 'Switch PoE on at port %d (%s)?',
        'Restart PoE', 'Restart PoE at port %d (%s)? The connected device is switched off briefly.', 'Ports', 'Searching', 'Delivering',
        'Fault', 'Test', 'Class %d', 'C%d', 'Faulty packets', 'Discarded packets'
    ];

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->RegisterPropertyString(Property::Host, '');
        $this->RegisterPropertyInteger(Property::Port, 161);
        $this->RegisterPropertyString(Property::ReadCommunity, '');
        $this->RegisterPropertyString(Property::WriteCommunity, '');
        $this->RegisterPropertyInteger(Property::Interval, 60);
        $this->RegisterPropertyBoolean(Property::VendorValues, false);
        $this->RegisterPropertyString(Property::ProtectedPorts, '');
        $this->RegisterPropertyBoolean(Property::RenameVariables, false);
        foreach (Property::NameOptions as $Option => $Default) {
            is_bool($Default) ? $this->RegisterPropertyBoolean($Option, $Default) : $this->RegisterPropertyString($Option, $Default);
        }
        foreach (array_keys(Property::PortOptions) as $Option) {
            $this->RegisterPropertyBoolean($Option, false);
        }
        $this->RegisterAttributeBoolean(self::CpuFromVendor, false);
        $this->RegisterTimer(self::Timer, 0, 'NETSW_Update($_IPS["TARGET"]);');
        $this->InitBuffers();
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        //Never delete this line!
        parent::ApplyChanges();
        $this->InitBuffers();
        $this->RegisterTile();
        $Host = $this->Host();
        $this->SetSummary($Host);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $Interval = $this->ReadPropertyInteger(Property::Interval);
        $Configured = ($Host !== '') && ($this->ReadPropertyString(Property::ReadCommunity) !== '');
        $this->SetTimerInterval(self::Timer, ($Configured && ($Interval > 0)) ? max($Interval, self::MinInterval) * 1000 : 0);
        if ($this->IsReplicationStandby()) {
            // Slave einer Replikation: nichts senden. Der Timer darf laufen, Symcon führt ihn erst nach einem Failover aus.
            // Beim Befördern ruft Symcon ApplyChanges für Instanzen im Status 106 auf. Ohne Host bleibt die Instanz inaktiv.
            $this->SetStatus(($Host === '') ? IS_INACTIVE : self::StatusStandby);
            return;
        }
        $this->RemoveDisabledVariables();
        if ($Host === '') {
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        if (!$Configured) {
            $this->SetStatus(self::StatusNoCommunity);
            return;
        }
        $this->Update();
    }

    /**
     * Interne Funktion des SDK.
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    /**
     * Interne Funktion des SDK.
     * Hinweise zum erkannten eigenen Port und zum erkannten Hersteller.
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $OwnPorts = $this->OwnPorts;
        if (count($OwnPorts) > 0) {
            $OwnPort = sprintf($this->Translate('Symcon is connected via port %s. This port was detected automatically and is always protected.'), implode(', ', $OwnPorts));
        } elseif ($this->OwnPortsChecked > 0) {
            $OwnPort = $this->Translate('ATTENTION: The port through which Symcon is connected could not be detected and is NOT protected automatically. Please enter it above.');
        } else {
            $OwnPort = $this->Translate('The port through which Symcon is connected is detected automatically with the first query.');
        }
        $ObjectID = $this->ObjectID;
        foreach ($Form['elements'] as &$Element) {
            if (($Element['name'] ?? '') === 'OwnPortInfo') {
                $Element['caption'] = $OwnPort;
            }
            if ((($Element['name'] ?? '') === 'VendorInfo') && ($ObjectID !== '')) {
                $Vendor = Vendors::Find($ObjectID);
                $Element['visible'] = true;
                $Element['caption'] = ($Vendor !== null)
                    ? sprintf($this->Translate('Detected manufacturer: %s. Manufacturer values are available.'), $Vendor::Name())
                    : sprintf($this->Translate('The module does not know any manufacturer values for this switch (sysObjectID %s). None are queried.'), $ObjectID);
            }
            if (($Element['name'] ?? '') === 'NamePanel') {
                $Items = array_column($Element['items'], 'name');
                $Element['items'][array_search(self::NamePreview, $Items, true)]['caption'] = $this->NamePreview($this->NameOptions());
            }
        }
        unset($Element);
        return (string) json_encode($Form);
    }

    /**
     * Interne Funktion des SDK.
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($this->ProcessTileAction($Ident, $Value)) {
            return;
        }
        if ($Ident === self::NamePreview) {
            // Formular: Beispiel mit den noch nicht übernommenen Einstellungen
            $this->UpdateFormField(self::NamePreview, 'caption', $this->NamePreview((array) json_decode((string) $Value, true) + Property::NameOptions));
            return;
        }
        if ($Ident === Action::PoeRecovery) {
            $this->RecoverPoe((int) $Value);
            return;
        }
        if (preg_match('/^' . str_replace('%d', '(\d+)', Variables::PortEnable) . '$/', $Ident, $Match)) {
            $this->SetPortEnabled((int) $Match[1], (bool) $Value);
            return;
        }
        if (preg_match('/^' . str_replace('%d', '(\d+)', Variables::PortPoeEnable) . '$/', $Ident, $Match)) {
            $this->SetPortPoe((int) $Match[1], (bool) $Value);
            return;
        }
        echo $this->Translate('Invalid Ident') . PHP_EOL;
    }

    /**
     * Liest alle Werte des Switches.
     *
     * @return bool true, wenn der Switch geantwortet hat
     */
    public function Update(): bool
    {
        if (!$this->CheckReady()) {
            return false;
        }
        if (!IPS_SemaphoreEnter($this->LockName(), self::LockWait)) {
            echo $this->Translate('The switch is busy with another request.') . PHP_EOL;
            return false;
        }
        try {
            $Reader = $this->CreateReader();
            $this->ApplyState($Reader->Read());
            if (($this->OwnPortsChecked + self::OwnPortsInterval) < time()) {
                $this->DetectOwnPorts($Reader);
            }
        } catch (SNMPException $Error) {
            $this->SendDebug('Update', $Error->getMessage(), 0);
            if ($this->FindIDForIdent(Variables::Reachable)) {
                $this->SetValue(Variables::Reachable, false);
            }
            if ($this->GetStatus() !== self::StatusUnreachable) {
                $this->SetStatus(self::StatusUnreachable);
            }
            $this->PushTile();
            echo $this->ErrorText($Error) . PHP_EOL;
            return false;
        } finally {
            IPS_SemaphoreLeave($this->LockName());
        }
        if ($this->GetStatus() !== IS_ACTIVE) {
            $this->SetStatus(IS_ACTIVE);
        }
        $this->PushTile();
        return true;
    }

    /**
     * Schaltet einen Port ein oder aus. Geschützte Ports lassen sich nicht ausschalten.
     *
     * @return bool true, wenn der Switch den neuen Zustand bestätigt hat
     */
    public function SetPortEnabled(int $Port, bool $Enable): bool
    {
        return $this->ControlPort($Port, !$Enable, function (SwitchReader $Reader, array $Data) use ($Port, $Enable): bool
        {
            $State = $Reader->SetPortEnabled($Data, $Enable);
            $this->ApplyPortSwitch($Port, 'enable', Variables::PortEnable, $State);
            return $State === $Enable;
        });
    }

    /**
     * Schaltet PoE an einem Port. An geschützten Ports lässt sich PoE nicht ausschalten.
     *
     * @return bool true, wenn der Switch den neuen Zustand bestätigt hat
     */
    public function SetPortPoe(int $Port, bool $Enable): bool
    {
        return $this->ControlPort($Port, !$Enable, function (SwitchReader $Reader, array $Data) use ($Port, $Enable): bool
        {
            $State = $Reader->SetPortPoe($Data, $Enable);
            $this->ApplyPortSwitch($Port, 'poeEnable', Variables::PortPoeEnable, $State);
            return $State === $Enable;
        }, true);
    }

    /**
     * Startet die PoE-Versorgung eines Ports neu: aus, kurz warten, an. Geschützte Ports sind ausgenommen.
     *
     * @return bool true, wenn PoE danach wieder eingeschaltet ist
     */
    public function RecoverPoe(int $Port): bool
    {
        return $this->ControlPort($Port, true, function (SwitchReader $Reader, array $Data) use ($Port): bool
        {
            if (!$Data['poeEnable']) {
                echo sprintf($this->Translate('PoE is switched off at port %d.'), $Port) . PHP_EOL;
                return true;
            }
            try {
                if ($Reader->SetPortPoe($Data, false)) {
                    return false;
                }
                sleep(SwitchReader::PoeRestartDelay);
            } finally {
                // Immer wieder einschalten, auch nach einem Fehler beim Ausschalten: Der Port darf nicht stromlos bleiben.
                try {
                    $State = $Reader->SetPortPoe($Data, true);
                } catch (SNMPException) {
                    $State = false;
                }
                if (!$State) {
                    $State = $Reader->SetPortPoe($Data, true);
                }
                $this->ApplyPortSwitch($Port, 'poeEnable', Variables::PortPoeEnable, $State);
            }
            return $State;
        }, true);
    }

    /**
     * Sammelt die Rohwerte des Switches ohne persönliche Angaben (Testdaten von Nutzern).
     * Herstellerwerte sind nur mit eingeschalteter Option enthalten.
     * Rückgabe als Data-URL: Der Formular-Button gibt sie per echo aus, die Konsole bietet sie zum Download an.
     *
     * @return string|false Data-URL (application/json, Base64), false bei einem Fehler
     */
    public function CollectTestData(): string|false
    {
        if (!$this->CheckReady()) {
            return false;
        }
        if (!IPS_SemaphoreEnter($this->LockName(), self::LockWait)) {
            echo $this->Translate('The switch is busy with another request.') . PHP_EOL;
            return false;
        }
        try {
            $Values = (new TestData($this->CreateClient()))->Collect($this->AllowedVendors());
        } catch (SNMPException $Error) {
            $this->SendDebug('Test data', $Error->getMessage(), 0);
            echo $this->ErrorText($Error) . PHP_EOL;
            return false;
        } finally {
            IPS_SemaphoreLeave($this->LockName());
        }
        $Data = [
            'module'             => static::class,
            'created'            => date('c'),
            'symcon'             => IPS_GetKernelVersion() . ' (' . IPS_GetKernelPlatform() . ')',
            'manufacturerOption' => $this->ReadPropertyBoolean(Property::VendorValues),
            'ownPorts'           => $this->OwnPorts
        ] + $Values;
        return 'data:application/json;base64,' . base64_encode((string) json_encode($Data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Daten der Kachel.
     */
    protected function GetTileData(): array
    {
        $Ports = [];
        $Protected = $this->ProtectedPorts();
        $Writable = $this->ReadPropertyString(Property::WriteCommunity) !== '';
        foreach ($this->Ports as $Number => $Port) {
            $Ports[] = [
                'port'      => $Number,
                'name'      => $Port['name'],
                'link'      => $Port['link'],
                'speed'     => $Port['speed'],
                'duplex'    => $Port['duplex'],
                'phys'      => $Port['phys'],
                'poe'       => $Port['poe'] ?? null,
                'poeState'  => $Port['poeState'] ?? null,
                'poeClass'  => $Port['poeClass'] ?? null,
                'poeEnable' => $this->TileSwitch(sprintf(Variables::PortPoeEnable, $Number), $Port['poeEnable'] ?? null),
                'enable'    => $this->TileSwitch(sprintf(Variables::PortEnable, $Number), $Port['enable']),
                'protected' => in_array($Number, $Protected, true),
                'recover'   => $Writable && isset($Port['poeIndex']),
                'rx'        => $Port['rx'] ?? null,
                'tx'        => $Port['tx'] ?? null,
                'errors'    => $Port['errors'],
                'discards'  => $Port['discards']
            ];
        }
        $Totals = $this->Totals;
        $Fans = [];
        foreach ($Totals['fans'] ?? [] as $Number => $State) {
            if ($State !== Variables::FanOk) {
                $Fans[] = $this->TileVariable(sprintf(Variables::Fan, $Number));
            }
        }
        return [
            'status'   => $this->TileVariable(Variables::Reachable),
            'cpu'      => $this->TileVariable(Variables::CpuUtil),
            'fans'     => array_values(array_filter($Fans)),
            'poeUsed'  => $Totals['poeUsed'] ?? null,
            'poeTotal' => $Totals['poeTotal'] ?? null,
            'ports'    => $Ports
        ];
    }

    /**
     * Texte des Kachel-Skripts.
     */
    protected function GetTileTextKeys(): array
    {
        return self::TileTexts;
    }

    /**
     * Kachel-Skript des Moduls.
     */
    protected function GetTileScriptFile(): string
    {
        return dirname(__DIR__) . '/libs/tile/switch.js';
    }

    /**
     * Anzeige der Ports.
     */
    protected function GetTileSharedScript(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/libs/tile/ports.js');
    }

    /**
     * Schalter für die Kachel: vorhandene Variable (beachtet eine vom Nutzer abgeschaltete Aktion).
     * Ohne Variable nur der Zustand, ohne Ident und nicht schaltbar.
     */
    private function TileSwitch(string $Ident, ?bool $Value): ?array
    {
        if ($Value === null) {
            return null;
        }
        return $this->TileVariable($Ident) ?? ['ident' => '', 'value' => $Value, 'action' => false];
    }

    /**
     * Leert den Laufzeitzustand.
     */
    private function InitBuffers(): void
    {
        $this->Ports = [];
        $this->Totals = [];
        $this->LastOctets = [];
        $this->ObjectID = '';
        $this->OwnPorts = [];
        $this->OwnPortsChecked = 0;
    }

    private function Host(): string
    {
        return trim($this->ReadPropertyString(Property::Host), " \t[]");
    }

    private function LockName(): string
    {
        return 'NETSW.' . $this->InstanceID;
    }

    /**
     * Prüft vor jeder Anfrage StandBy und Konfiguration und meldet, warum nichts gesendet wird.
     */
    private function CheckReady(): bool
    {
        if ($this->IsReplicationStandby()) {
            echo $this->Translate('This system is in standby, no request is sent.') . PHP_EOL;
            return false;
        }
        if (($this->Host() === '') || ($this->ReadPropertyString(Property::ReadCommunity) === '')) {
            echo $this->Translate('Host and read community are required.') . PHP_EOL;
            return false;
        }
        return true;
    }

    /**
     * Hersteller, deren Werte abgefragt werden dürfen (Option „Herstellerwerte“).
     */
    private function AllowedVendors(): array
    {
        return $this->ReadPropertyBoolean(Property::VendorValues) ? Vendors::All : [];
    }

    /**
     * Zugang zum Switch. Ins Debug gehen nur Anfragen ohne Community, nie Rohpakete.
     */
    private function CreateClient(): Client
    {
        $Write = $this->ReadPropertyString(Property::WriteCommunity);
        return new Client(
            new UDPTransport($this->Host(), $this->ReadPropertyInteger(Property::Port)),
            new CommunityV2c($this->ReadPropertyString(Property::ReadCommunity)),
            ($Write !== '') ? new CommunityV2c($Write) : null,
            function (string $Text): void
            {
                $this->SendDebug('SNMP', $Text, 0);
            }
        );
    }

    /**
     * Auswertung der Werte des Switches.
     */
    private function CreateReader(): SwitchReader
    {
        return new SwitchReader(
            $this->CreateClient(),
            function (string $Name, string $Text): void
            {
                $this->SendDebug($Name, $Text, 0);
            },
            $this->AllowedVendors()
        );
    }

    /**
     * Fehlermeldung für den Nutzer.
     */
    private function ErrorText(SNMPException $Error): string
    {
        return match (true) {
            $Error instanceof NoWriteResponseException => $this->Translate('The switch does not respond to write requests. Please check the write community.'),
            $Error instanceof TimeoutException         => $this->Translate('The switch does not respond. Please check host and read community.'),
            $Error instanceof ErrorStatusException     => sprintf($this->Translate('The switch rejected the request: %s'), $Error->getMessage()),
            default                                    => sprintf($this->Translate('SNMP error: %s'), $Error->getMessage())
        };
    }

    /**
     * Gemeinsamer Ablauf beim Schalten: Zugang, Port und Schutz prüfen, schalten, Fehler melden.
     *
     * @param bool $Off Die Aktion schaltet (auch nur kurz) ab und ist an geschützten Ports verboten
     * @param Closure $Run function (SwitchReader $Reader, array $Data): bool, false = Zustand nicht übernommen
     */
    private function ControlPort(int $Port, bool $Off, Closure $Run, bool $Poe = false): bool
    {
        if (!$this->CheckReady()) {
            return false;
        }
        if ($this->ReadPropertyString(Property::WriteCommunity) === '') {
            echo $this->Translate('Switching requires the write community.') . PHP_EOL;
            return false;
        }
        // Zuordnung der Ports fehlt noch (z. B. Switch war beim Start nicht erreichbar)
        if ((count($this->Ports) === 0) && !$this->Update()) {
            return false;
        }
        if (!isset($this->Ports[$Port])) {
            echo sprintf($this->Translate('Port %d does not exist.'), $Port) . PHP_EOL;
            return false;
        }
        if ($Poe && !isset($this->Ports[$Port]['poeIndex'])) {
            echo sprintf($this->Translate('Port %d does not support PoE.'), $Port) . PHP_EOL;
            return false;
        }
        if (!IPS_SemaphoreEnter($this->LockName(), self::LockWait)) {
            echo $this->Translate('The switch is busy with another request.') . PHP_EOL;
            return false;
        }
        try {
            $Reader = $this->CreateReader();
            if ($Off) {
                // Vor dem Abschalten neu erkennen: Symcon kann inzwischen an einem anderen Port hängen.
                $this->DetectOwnPorts($Reader);
                if (in_array($Port, $this->ProtectedPorts(), true)) {
                    echo sprintf($this->Translate('Port %d is protected and cannot be switched off.'), $Port) . PHP_EOL;
                    return false;
                }
            }
            if (!$Run($Reader, $this->Ports[$Port])) {
                echo sprintf($this->Translate('The switch did not accept the new state of port %d.'), $Port) . PHP_EOL;
                return false;
            }
            return true;
        } catch (SNMPException $Error) {
            $this->SendDebug('Control', $Error->getMessage(), 0);
            echo $this->ErrorText($Error) . PHP_EOL;
            return false;
        } finally {
            IPS_SemaphoreLeave($this->LockName());
            $this->PushTile();
        }
    }

    /**
     * Übernimmt den nach dem Schalten gelesenen Zustand.
     */
    private function ApplyPortSwitch(int $Port, string $Field, string $Template, bool $State): void
    {
        $Ports = $this->Ports;
        $Ports[$Port][$Field] = $State;
        if (!$State) {
            // Bis zur nächsten Abfrage nichts Veraltetes zeigen
            if ($Field === 'poeEnable') {
                $Ports[$Port]['poeState'] = null;
                $Ports[$Port]['poeClass'] = null;
                if (isset($Ports[$Port]['poe'])) {
                    $Ports[$Port]['poe'] = 0.0;
                }
            } else {
                $Ports[$Port]['link'] = false;
                $Ports[$Port]['speed'] = 0;
            }
        }
        $this->Ports = $Ports;
        $Ident = sprintf($Template, $Port);
        if ($this->FindIDForIdent($Ident)) {
            $this->SetValue($Ident, $State);
        }
    }

    /**
     * Geschützte Ports: automatisch erkannter Port von Symcon und Eigenschaft „Geschützte Ports“.
     *
     * @return int[]
     */
    private function ProtectedPorts(): array
    {
        return array_values(array_unique(array_merge($this->OwnPorts, SwitchReader::ParsePorts($this->ReadPropertyString(Property::ProtectedPorts)))));
    }

    /**
     * Sucht den Port, hinter dem Symcon hängt. Gelingt das nicht, bleibt ein früher erkannter Port geschützt.
     */
    private function DetectOwnPorts(SwitchReader $Reader): void
    {
        try {
            $Ports = $Reader->FindOwnPorts($this->Ports);
        } catch (SNMPException $Error) {
            $this->SendDebug('Own port', $Error->getMessage(), 0);
            $Ports = [];
        }
        if (count($Ports) > 0) {
            $this->OwnPorts = $Ports;
        }
        $this->OwnPortsChecked = time();
        $this->SendDebug('Own port', (count($Ports) > 0) ? implode(', ', $Ports) : 'not found', 0);
    }

    /**
     * Übernimmt einen gelesenen Stand in Puffer und Statusvariablen.
     */
    private function ApplyState(array $State): void
    {
        foreach (SwitchReader::Rates($State, $this->LastOctets) as $Number => $Rates) {
            $State['ports'][$Number] += $Rates;
        }
        $this->LastOctets = [
            'uptime' => $State['uptime'],
            'octets' => array_map(fn (array $Port): array => [$Port['in'], $Port['out']], $State['ports'])
        ];
        $this->Ports = $State['ports'];
        $this->Totals = array_intersect_key($State, array_flip(['poeUsed', 'poeTotal', 'fans']));
        $this->ObjectID = $State['objectId'];
        if (isset($State['cpuVendor']) && ($State['cpuVendor'] !== $this->ReadAttributeBoolean(self::CpuFromVendor))) {
            $this->WriteAttributeBoolean(self::CpuFromVendor, $State['cpuVendor']);
        }

        $Options = [];
        foreach (array_keys(Property::PortOptions) as $Option) {
            $Options[$Option] = $this->ReadPropertyBoolean($Option);
        }
        $Writable = $this->ReadPropertyString(Property::WriteCommunity) !== '';
        $Rename = $this->ReadPropertyBoolean(Property::RenameVariables);
        // Übersetzungen und Einstellungen einmal je Abfrage holen: je Variable dauert das bei vielen Ports mehrere Sekunden
        $NameOptions = $this->NameOptions();
        $Labels = [];
        $Presentations = [];
        foreach (Variables::Values($State, time(), $Options) as [$Template, $Number, $Value]) {
            $Ident = Variables::Ident($Template, $Number);
            $Exists = $this->FindIDForIdent($Ident) > 0;
            // PoE ist nur über die Tabelle nach RFC 3621 schaltbar, nicht über Herstellerwerte
            $Switchable = $Writable && (($Template !== Variables::PortPoeEnable) || isset($State['ports'][$Number]['poeIndex']));
            $Labels[$Template] ??= $this->Translate(Variables::Definitions[$Template][Definition::Name]);
            $Presentations[$Template][(int) $Switchable] ??= $this->VariablePresentation($Template, $Switchable);
            $Name = self::VariableName($Template, $Number, ($Number === null) ? '' : ($State['ports'][$Number]['name'] ?? ''), $Labels[$Template], $NameOptions);
            $this->RegisterDefinedVariable($Template, $Number, $Name, $Presentations[$Template][(int) $Switchable], $Switchable);
            if ($Rename && $Exists && self::IsPortVariable($Template)) {
                $this->UpdatePortName($Ident, $Name);
            }
            if ($Exists && ($Ident === Variables::RunningSince) && (abs($this->GetValue($Ident) - $Value) < Variables::StartTimeTolerance)) {
                continue;
            }
            $this->SetValue($Ident, $Value);
        }
    }

    private static function IsPortVariable(string $Template): bool
    {
        return str_starts_with($Template, 'Port%d');
    }

    /**
     * Name einer Variable. Port-Variablen heißen wie der Port im Switch, z. B. „Kamera PoE“; den Aufbau legen die
     * Einstellungen fest (siehe PortName).
     *
     * @param string $PortName Portname laut Switch (ifAlias)
     * @param string $Label Übersetzte Bezeichnung aus der Definition
     * @param array $Options Einstellungen zum Aufbau (siehe NameOptions)
     */
    private static function VariableName(string $Template, ?int $Number, string $PortName, string $Label, array $Options): string
    {
        if ($Number === null) {
            return $Label;
        }
        if (!self::IsPortVariable($Template)) {
            return sprintf($Label, $Number);
        }
        return PortName::Build($Label, $Template === Variables::PortEnable, $Number, $PortName, $Options);
    }

    /**
     * Gespeicherte Einstellungen zum Aufbau der Namen.
     */
    private function NameOptions(): array
    {
        $Options = [];
        foreach (Property::NameOptions as $Option => $Default) {
            $Options[$Option] = is_bool($Default) ? $this->ReadPropertyBoolean($Option) : $this->ReadPropertyString($Option);
        }
        return $Options;
    }

    /**
     * Beispiel im Formular: Namen der Variablen „aktiv“, „PoE“ und „Verbindung“, mit und ohne Portname, je Zeile ein Name.
     */
    private function NamePreview(array $Options): string
    {
        $Names = fn (int $Number, string $PortName): string => implode("\n", array_map(
            fn (string $Template): string => '„' . self::VariableName($Template, $Number, $PortName, $this->Translate(Variables::Definitions[$Template][Definition::Name]), $Options) . '“',
            [Variables::PortEnable, Variables::PortPoeEnable, Variables::PortLink]
        ));
        return $this->Translate('Example: port 7 with the name "Camera" becomes:') . "\n" . $Names(7, $this->Translate('Camera')) . "\n\n"
            . $this->Translate('Port 8 without a name becomes:') . "\n" . $Names(8, '');
    }

    /**
     * Passt den Namen einer vorhandenen Port-Variable an den Portnamen im Switch an.
     *
     * @symcon Umbenannt werden nur eigene Variablen und nur, wenn der Nutzer die Option „Variablen automatisch umbenennen“
     * eingeschaltet hat (Standard: aus). Dann folgen alle Port-Variablen dem Portnamen, auch selbst benannte. Formular und
     * README weisen darauf hin.
     */
    private function UpdatePortName(string $Ident, string $Name): void
    {
        $VariableID = $this->FindIDForIdent($Ident);
        $Current = IPS_GetName($VariableID);
        if ($Current !== $Name) {
            $this->SendDebug('Rename', $Current . ' => ' . $Name, 0);
            IPS_SetName($VariableID, $Name);
        }
    }

    /**
     * Legt eine Variable nach ihrer Definition an bzw. aktualisiert ihre Standard-Darstellung.
     * Name und Position gelten nur beim Anlegen, danach gehören sie dem Nutzer.
     *
     * @param string $Name Name einer neuen Variable (siehe VariableName)
     * @param array $Presentation Übersetzte Darstellung (siehe VariablePresentation)
     * @param bool $Writable Schalten ist möglich (Schreib-Community vorhanden)
     */
    private function RegisterDefinedVariable(string $Template, ?int $Number, string $Name, array $Presentation, bool $Writable): void
    {
        $Definition = Variables::Definitions[$Template];
        $Ident = Variables::Ident($Template, $Number);
        $Switchable = isset($Definition[Definition::ReadOnly]);
        $Position = Variables::Position($Template, $Number);
        switch ($Definition[Definition::Type]) {
            case VARIABLETYPE_BOOLEAN:
                $this->RegisterVariableBoolean($Ident, $Name, $Presentation, $Position);
                break;
            case VARIABLETYPE_INTEGER:
                $this->RegisterVariableInteger($Ident, $Name, $Presentation, $Position);
                break;
            case VARIABLETYPE_FLOAT:
                $this->RegisterVariableFloat($Ident, $Name, $Presentation, $Position);
                break;
            default:
                $this->RegisterVariableString($Ident, $Name, $Presentation, $Position);
        }
        if ($Switchable) {
            $Writable ? $this->EnableAction($Ident) : $this->DisableAction($Ident);
        }
    }

    /**
     * Übersetzte Darstellung einer Variable. Schalter haben ohne Schreibrecht eine reine Anzeige.
     */
    private function VariablePresentation(string $Template, bool $Writable): array
    {
        $Definition = Variables::Definitions[$Template];
        return $this->TranslatePresentation($Definition[(!$Writable && isset($Definition[Definition::ReadOnly])) ? Definition::ReadOnly : Definition::Presentation]);
    }

    /**
     * Übersetzt die angezeigten Texte einer Darstellung und kodiert die Listen als JSON.
     */
    private function TranslatePresentation(array $Presentation): array
    {
        foreach (Presentation::TextParameters as $Parameter) {
            if (isset($Presentation[$Parameter])) {
                $Presentation[$Parameter] = $this->Translate($Presentation[$Parameter]);
            }
        }
        foreach (Presentation::TextFields as $List => $Fields) {
            if (!isset($Presentation[$List])) {
                continue;
            }
            // Ohne PHP-Referenz auf $Presentation[$List]: Symcon 9.1 löst Referenzen beim Registrieren nicht auf.
            $Entries = [];
            foreach ($Presentation[$List] as $Entry) {
                foreach ($Fields as $Field) {
                    if (($Entry[$Field] ?? '') !== '') {
                        $Entry[$Field] = $this->Translate($Entry[$Field]);
                    }
                }
                $Entries[] = $Entry;
            }
            $Presentation[$List] = json_encode($Entries);
        }
        return $Presentation;
    }

    /**
     * Löscht die Variablen abgewählter Optionen (Hinweis im Formular).
     */
    private function RemoveDisabledVariables(): void
    {
        $Templates = [];
        if (!$this->ReadPropertyBoolean(Property::VendorValues)) {
            $Templates = Property::VendorVariables;
            // Liefert der Switch die CPU-Auslastung auch nach RFC, bleibt ihre Variable samt Archiv erhalten.
            if ($this->ReadAttributeBoolean(self::CpuFromVendor)) {
                $Templates[] = Variables::CpuUtil;
                $this->WriteAttributeBoolean(self::CpuFromVendor, false);
            }
        }
        foreach (Property::PortOptions as $Option => $Names) {
            if (!$this->ReadPropertyBoolean($Option)) {
                $Templates = array_merge($Templates, $Names);
            }
        }
        if (count($Templates) === 0) {
            return;
        }
        $Pattern = '/^(' . implode('|', array_map(fn (string $Template) => str_replace('%d', '\d+', $Template), $Templates)) . ')$/';
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $ChildID) {
            $Ident = IPS_GetObject($ChildID)['ObjectIdent'];
            if (($Ident !== '') && preg_match($Pattern, $Ident)) {
                $this->UnregisterVariable($Ident);
            }
        }
    }
}
