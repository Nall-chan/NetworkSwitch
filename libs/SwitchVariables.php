<?php

declare(strict_types=1);

/**
 * Eigenschaften, Statusvariablen und ihre Darstellungen.
 * Symbole, Farben und Einheiten wie bei den Switches der Omada-Library desselben Autors.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.1
 */

namespace NetworkSwitch;

/**
 * Eigenschaften der Instanz.
 */
class Property
{
    public const Host = 'Host';
    public const Port = 'Port';
    public const ReadCommunity = 'ReadCommunity';
    public const WriteCommunity = 'WriteCommunity';
    public const Interval = 'Interval';
    public const VendorValues = 'VendorValues';
    public const ProtectedPorts = 'ProtectedPorts';
    public const PortLink = 'PortLink';
    /** Port-Variablen folgen dem Portnamen des Switches */
    public const RenameVariables = 'RenameVariables';
    public const NamePrefix = 'NamePrefix';
    public const NameNumber = 'NameNumber';
    public const NameType = 'NameType';
    public const NameOmitActive = 'NameOmitActive';
    public const NameSuffix = 'NameSuffix';
    public const PortSpeed = 'PortSpeed';
    public const PortSwitch = 'PortSwitch';
    public const PortPoeSwitch = 'PortPoeSwitch';
    public const PortPoe = 'PortPoe';
    public const PortTraffic = 'PortTraffic';
    /** Im Formular ausgeblendet und nicht dokumentiert, per IPS_SetProperty nutzbar */
    public const PortErrors = 'PortErrors';

    /**
     * Optionen der Port-Variablen: Eigenschaft => Vorlagen der Variablen.
     * Die Kachel zeigt die Werte auch ohne Variablen.
     */
    public const PortOptions = [
        self::PortLink      => [Variables::PortLink],
        self::PortSpeed     => [Variables::PortSpeed],
        self::PortSwitch    => [Variables::PortEnable],
        self::PortPoeSwitch => [Variables::PortPoeEnable],
        self::PortPoe       => [Variables::PortPoe],
        self::PortTraffic   => [Variables::PortRx, Variables::PortTx],
        self::PortErrors    => [Variables::PortErrors, Variables::PortDiscards]
    ];

    /** Aufbau der Namen der Port-Variablen (siehe PortName): Eigenschaft => Standardwert */
    public const NameOptions = [
        self::NamePrefix     => '',
        self::NameNumber     => false,
        self::NameType       => true,
        self::NameOmitActive => true,
        self::NameSuffix     => ''
    ];

    /** Variablen, die es nur mit der Option „Herstellerwerte“ gibt. Die CPU-Auslastung liefern manche Switches auch nach RFC. */
    public const VendorVariables = [Variables::Fan, Variables::PortPoe];
}

/**
 * Darstellungen (Werte der gleichnamigen Kernel-Konstanten).
 * Als eigene Konstanten abgelegt, damit die Mindestversion keine Rolle spielt.
 */
class Presentation
{
    public const Value = '{3319437D-7CDE-699D-750A-3C6A3841FA75}';
    public const Switch = '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}';
    public const DateTime = '{497C4845-27FA-6E4F-AE37-5D951D3BDBF9}';

    /**
     * Vollständiges Intervall der Wertanzeige: genau die Felder der SDK-Doku, keine weiteren.
     */
    public const Interval = [
        'IntervalMinValue'   => 0,
        'IntervalMaxValue'   => 0,
        'ConstantActive'     => false,
        'ConstantValue'      => '',
        'ConversionFactor'   => 1,
        'ColorActive'        => false,
        'ColorValue'         => -1,
        'DigitsActive'       => false,
        'DigitsValue'        => 0,
        'IconActive'         => false,
        'IconValue'          => '',
        'PrefixActive'       => false,
        'PrefixValue'        => '',
        'SuffixActive'       => false,
        'SuffixValue'        => ''
    ];

    /**
     * Eintrag in OPTIONS der Wertanzeige (Felder der SDK-Doku) ohne `Value`.
     */
    public const Option = [
        'Caption'     => '',
        'IconActive'  => false,
        'IconValue'   => '',
        'ColorActive' => false,
        'ColorValue'  => -1
    ];

    /** Parameter mit angezeigtem Text */
    public const TextParameters = ['PREFIX', 'SUFFIX'];

    /** Felder mit angezeigtem Text je Liste */
    public const TextFields = [
        'OPTIONS'   => ['Caption'],
        'INTERVALS' => ['ConstantValue', 'PrefixValue', 'SuffixValue']
    ];
}

/**
 * Schlüssel einer Variablendefinition.
 */
class Definition
{
    public const Type = 'Type';
    public const Name = 'Name';
    public const Position = 'Position';
    public const Presentation = 'Presentation';

    /** Darstellung ohne Aktion. Ist sie vorhanden, ist die Variable mit Schreib-Community bedienbar. */
    public const ReadOnly = 'ReadOnly';
}

/**
 * Idents und Definitionen der Statusvariablen. Idents mit %d sind Vorlagen (Port bzw. Lüfter).
 */
class Variables
{
    public const Reachable = 'Reachable';
    public const CpuUtil = 'CpuUtil';
    public const RunningSince = 'RunningSince';
    public const SystemName = 'SystemName';
    public const Firmware = 'Firmware';
    public const PortsUp = 'PortsUp';
    public const PoePower = 'PoePower';
    public const PoeTotal = 'PoeTotal';
    public const Fan = 'Fan%d';
    public const PortLink = 'Port%dLink';
    public const PortSpeed = 'Port%dSpeed';
    public const PortEnable = 'Port%dEnable';
    public const PortPoeEnable = 'Port%dPoeEnable';
    public const PortPoe = 'Port%dPoe';
    public const PortRx = 'Port%dRx';
    public const PortTx = 'Port%dTx';
    public const PortErrors = 'Port%dErrors';
    public const PortDiscards = 'Port%dDiscards';

    /** Lüfterzustand „in Ordnung“ (hpicfFanState) */
    public const FanOk = 5;

    /** Kleine Sprünge der berechneten Startzeit ignorieren (Sekunden) */
    public const StartTimeTolerance = 120;

    /**
     * Definitionen je Ident (Vorlage). Texte werden bei der Registrierung übersetzt.
     */
    public const Definitions = [
        self::Reachable => [
            Definition::Type         => VARIABLETYPE_BOOLEAN,
            Definition::Name         => 'Connection state',
            Definition::Position     => 1,
            Definition::Presentation => [
                'PRESENTATION' => Presentation::Value,
                'ICON'         => 'circle-check',
                'OPTIONS'      => [
                    ['Value' => false, 'Caption' => 'Disconnected', 'ColorActive' => true, 'ColorValue' => self::Red] + Presentation::Option,
                    ['Value' => true, 'Caption' => 'Connected', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Option
                ]
            ]
        ],
        self::CpuUtil => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'CPU utilization',
            Definition::Position     => 2,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'microchip', 'SUFFIX' => ' %', 'MIN' => 0, 'MAX' => 100]
        ],
        self::RunningSince => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'Running since',
            Definition::Position     => 4,
            Definition::Presentation => ['PRESENTATION' => Presentation::DateTime, 'DATE' => 1, 'MONTH_TEXT' => false, 'DAY_OF_THE_WEEK' => false, 'TIME' => 1]
        ],
        self::SystemName => [
            Definition::Type         => VARIABLETYPE_STRING,
            Definition::Name         => 'System name',
            Definition::Position     => 5,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'list']
        ],
        self::Firmware => [
            Definition::Type         => VARIABLETYPE_STRING,
            Definition::Name         => 'Device and firmware',
            Definition::Position     => 6,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'barcode', 'MULTILINE' => true]
        ],
        self::PortsUp => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'Ports up',
            Definition::Position     => 7,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'network-wired']
        ],
        self::PoePower => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'PoE power',
            Definition::Position     => 30,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'bolt', 'SUFFIX' => ' W']
        ],
        self::PoeTotal => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'PoE power total',
            Definition::Position     => 31,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'bolt', 'SUFFIX' => ' W']
        ],
        self::Fan => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'Fan %s',
            Definition::Position     => 40,
            Definition::Presentation => [
                'PRESENTATION'     => Presentation::Value,
                'ICON'             => 'fan',
                'INTERVALS_ACTIVE' => true,
                'INTERVALS'        => [
                    ['IntervalMinValue' => 0, 'IntervalMaxValue' => 0, 'ConstantActive' => true, 'ConstantValue' => 'Failed', 'ColorActive' => true, 'ColorValue' => self::Red] + Presentation::Interval,
                    ['IntervalMinValue' => 1, 'IntervalMaxValue' => 1, 'ConstantActive' => true, 'ConstantValue' => 'Removed', 'ColorActive' => true, 'ColorValue' => self::Orange] + Presentation::Interval,
                    ['IntervalMinValue' => 2, 'IntervalMaxValue' => 2, 'ConstantActive' => true, 'ConstantValue' => 'Off', 'ColorActive' => true, 'ColorValue' => self::Orange] + Presentation::Interval,
                    ['IntervalMinValue' => 3, 'IntervalMaxValue' => 3, 'ConstantActive' => true, 'ConstantValue' => 'Too slow', 'ColorActive' => true, 'ColorValue' => self::Orange] + Presentation::Interval,
                    ['IntervalMinValue' => 4, 'IntervalMaxValue' => 4, 'ConstantActive' => true, 'ConstantValue' => 'Too fast', 'ColorActive' => true, 'ColorValue' => self::Orange] + Presentation::Interval,
                    ['IntervalMinValue' => 5, 'IntervalMaxValue' => 5, 'ConstantActive' => true, 'ConstantValue' => 'In order', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 6, 'IntervalMaxValue' => 6, 'ConstantActive' => true, 'ConstantValue' => 'Maximum', 'ColorActive' => true, 'ColorValue' => self::Orange] + Presentation::Interval,
                    ['IntervalMinValue' => 7, 'IntervalMaxValue' => 7, 'ConstantActive' => true, 'ConstantValue' => 'Warning', 'ColorActive' => true, 'ColorValue' => self::Orange] + Presentation::Interval
                ]
            ]
        ],
        self::PortLink => [
            Definition::Type         => VARIABLETYPE_BOOLEAN,
            Definition::Name         => 'Port %s link',
            Definition::Position     => 100,
            Definition::Presentation => [
                'PRESENTATION' => Presentation::Value,
                'ICON'         => 'circle-check',
                'OPTIONS'      => [
                    ['Value' => false, 'Caption' => 'Down', 'ColorActive' => true, 'ColorValue' => self::Grey] + Presentation::Option,
                    ['Value' => true, 'Caption' => 'Up', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Option
                ]
            ]
        ],
        self::PortSpeed => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'Port %s speed',
            Definition::Position     => 101,
            // Ohne Aktion gibt es für Integer keine Aufzählung, daher je Wert ein Intervall. Farben wie die Buchsen der Kachel.
            // Andere Werte erscheinen als Zahl in Mbit/s.
            Definition::Presentation => [
                'PRESENTATION'     => Presentation::Value,
                'SUFFIX'           => ' Mbit/s',
                'INTERVALS_ACTIVE' => true,
                'INTERVALS'        => [
                    ['IntervalMinValue' => 0, 'IntervalMaxValue' => 0, 'ConstantActive' => true, 'ConstantValue' => 'No link', 'ColorActive' => true, 'ColorValue' => self::Grey] + Presentation::Interval,
                    ['IntervalMinValue' => 10, 'IntervalMaxValue' => 10, 'ConstantActive' => true, 'ConstantValue' => '10 Mbit/s', 'ColorActive' => true, 'ColorValue' => self::Yellow] + Presentation::Interval,
                    ['IntervalMinValue' => 100, 'IntervalMaxValue' => 100, 'ConstantActive' => true, 'ConstantValue' => '100 Mbit/s', 'ColorActive' => true, 'ColorValue' => self::Yellow] + Presentation::Interval,
                    ['IntervalMinValue' => 1000, 'IntervalMaxValue' => 1000, 'ConstantActive' => true, 'ConstantValue' => '1 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 2500, 'IntervalMaxValue' => 2500, 'ConstantActive' => true, 'ConstantValue' => '2.5 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 5000, 'IntervalMaxValue' => 5000, 'ConstantActive' => true, 'ConstantValue' => '5 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 10000, 'IntervalMaxValue' => 10000, 'ConstantActive' => true, 'ConstantValue' => '10 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 25000, 'IntervalMaxValue' => 25000, 'ConstantActive' => true, 'ConstantValue' => '25 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 40000, 'IntervalMaxValue' => 40000, 'ConstantActive' => true, 'ConstantValue' => '40 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 50000, 'IntervalMaxValue' => 50000, 'ConstantActive' => true, 'ConstantValue' => '50 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval,
                    ['IntervalMinValue' => 100000, 'IntervalMaxValue' => 100000, 'ConstantActive' => true, 'ConstantValue' => '100 Gbit/s', 'ColorActive' => true, 'ColorValue' => self::Green] + Presentation::Interval
                ]
            ]
        ],
        self::PortPoe => [
            Definition::Type         => VARIABLETYPE_FLOAT,
            Definition::Name         => 'Port %s PoE power',
            Definition::Position     => 102,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'bolt', 'SUFFIX' => ' W', 'DIGITS' => 1]
        ],
        self::PortRx => [
            Definition::Type         => VARIABLETYPE_FLOAT,
            Definition::Name         => 'Port %s receive rate',
            Definition::Position     => 103,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'SUFFIX' => ' Mbit/s', 'DIGITS' => 2]
        ],
        self::PortTx => [
            Definition::Type         => VARIABLETYPE_FLOAT,
            Definition::Name         => 'Port %s transmit rate',
            Definition::Position     => 104,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'SUFFIX' => ' Mbit/s', 'DIGITS' => 2]
        ],
        self::PortPoeEnable => [
            Definition::Type         => VARIABLETYPE_BOOLEAN,
            Definition::Name         => 'Port %s PoE',
            Definition::Position     => 105,
            Definition::Presentation => ['PRESENTATION' => Presentation::Switch, 'ICON_TRUE' => 'bolt', 'ICON_FALSE' => 'bolt', 'USE_ICON_FALSE' => false],
            Definition::ReadOnly     => ['PRESENTATION' => Presentation::Value, 'ICON' => 'bolt', 'OPTIONS' => self::OnOff]
        ],
        self::PortEnable => [
            Definition::Type         => VARIABLETYPE_BOOLEAN,
            Definition::Name         => 'Port %s active',
            Definition::Position     => 106,
            Definition::Presentation => ['PRESENTATION' => Presentation::Switch, 'ICON_TRUE' => 'network-wired', 'ICON_FALSE' => 'network-wired', 'USE_ICON_FALSE' => false],
            Definition::ReadOnly     => ['PRESENTATION' => Presentation::Value, 'ICON' => 'network-wired', 'OPTIONS' => self::OnOff]
        ],
        self::PortErrors => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'Port %s faulty packets',
            Definition::Position     => 107,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'circle-exclamation']
        ],
        self::PortDiscards => [
            Definition::Type         => VARIABLETYPE_INTEGER,
            Definition::Name         => 'Port %s discarded packets',
            Definition::Position     => 108,
            Definition::Presentation => ['PRESENTATION' => Presentation::Value, 'ICON' => 'circle-exclamation']
        ]
    ];

    /** Farben der Wertanzeige. */
    private const Green = 0x19D400;
    private const Red = 0xF54F43;
    private const Orange = 0xFF9800;
    private const Yellow = 0xFFC107;
    private const Grey = 0x808080;

    /** Beschriftung eines Schalters ohne Aktion */
    private const OnOff = [
        ['Value' => false, 'Caption' => 'Off'] + Presentation::Option,
        ['Value' => true, 'Caption' => 'On'] + Presentation::Option
    ];

    /**
     * Konkreter Ident aus Vorlage und Nummer.
     */
    public static function Ident(string $Template, ?int $Number): string
    {
        return ($Number === null) ? $Template : sprintf($Template, $Number);
    }

    /**
     * Position einer Variable; Portvariablen stehen je Port beieinander.
     */
    public static function Position(string $Template, ?int $Number): int
    {
        $Position = self::Definitions[$Template][Definition::Position];
        if ($Number === null) {
            return $Position;
        }
        return ($Position >= 100) ? $Position + $Number * 10 : $Position + $Number;
    }

    /**
     * Werte der Statusvariablen aus einem Stand des Switches. Was der Switch nicht liefert, fehlt (fehlend ≠ 0).
     *
     * @param array $State Stand aus SwitchReader::Read, Ports ergänzt um rx und tx
     * @param array<string, bool> $Options Port-Optionen: Eigenschaft => gewählt
     * @return array<int, array{0: string, 1: int|null, 2: mixed}> Vorlage, Nummer, Wert
     */
    public static function Values(array $State, int $Now, array $Options): array
    {
        $Values = [
            [self::Reachable, null, true],
            [self::RunningSince, null, $Now - intdiv($State['uptime'], 100)],
            [self::SystemName, null, $State['name']],
            [self::Firmware, null, $State['descr']],
            [self::PortsUp, null, count(array_filter(array_column($State['ports'], 'link')))],
            [self::PoePower, null, $State['poeUsed'] ?? null],
            [self::PoeTotal, null, $State['poeTotal'] ?? null],
            [self::CpuUtil, null, $State['cpu'] ?? null]
        ];
        foreach ($State['fans'] ?? [] as $Number => $Fan) {
            $Values[] = [self::Fan, $Number, $Fan];
        }
        $Fields = [
            self::PortLink      => 'link',
            self::PortSpeed     => 'speed',
            self::PortEnable    => 'enable',
            self::PortPoeEnable => 'poeEnable',
            self::PortPoe       => 'poe',
            self::PortRx        => 'rx',
            self::PortTx        => 'tx',
            self::PortErrors    => 'errors',
            self::PortDiscards  => 'discards'
        ];
        foreach (Property::PortOptions as $Option => $Templates) {
            if (!($Options[$Option] ?? false)) {
                continue;
            }
            foreach ($State['ports'] as $Number => $Port) {
                foreach ($Templates as $Template) {
                    $Values[] = [$Template, $Number, $Port[$Fields[$Template]] ?? null];
                }
            }
        }
        return array_values(array_filter($Values, fn (array $Value) => $Value[2] !== null));
    }
}
