[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FNetworkSwitch%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-netzwerk-switch-per-snmp-auslesen-steuern-und-als-kachel-darstellen/145392)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FNetworkSwitch%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v80-v81-q3-2025/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/NetworkSwitch/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/NetworkSwitch/actions)
[![Run Tests](https://github.com/Nall-chan/NetworkSwitch/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/NetworkSwitch/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#3-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#3-spenden)

# Netzwerk-Switch <!-- omit in toc -->

Bindet verwaltbare Netzwerk-Switches per SNMP an Symcon an: Ports, PoE und Gerätewerte anzeigen, Ports und PoE schalten.

> [!WARNING]
> Die Library befindet sich in der Testphase. Lesen und Schalten (Port und PoE) sind an einem Aruba 2930F geprüft. Statusvariablen und Funktionen können sich bis zur Version 1.00 noch ändern.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)
- [5. Statusvariablen](#5-statusvariablen)
- [6. Visualisierung](#6-visualisierung)
- [7. PHP-Befehlsreferenz](#7-php-befehlsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. GUID der Module](#1-guid-der-module)
  - [2. Changelog](#2-changelog)
  - [3. Spenden](#3-spenden)
- [10. Lizenz](#10-lizenz)
- [11. Rechtliche Hinweise](#11-rechtliche-hinweise)

## 1. Funktionsumfang

- Eigene Kachel mit der Frontansicht des Switches: Verbindung, Geschwindigkeit und PoE je Port.
- Je Port: Name, Verbindung, Geschwindigkeit, Halb-/Vollduplex, Anschlussart, Empfangs- und Senderate, fehlerhafte und verworfene Pakete, PoE-Zustand und PoE-Klasse.
- Ports ein- und ausschalten, PoE ein- und ausschalten, PoE neu starten (z. B. für eine hängende Kamera).
- Schutz vor dem Aussperren: Der Port, an dem Symcon hängt, wird erkannt und lässt sich nicht abschalten. Weitere Ports lassen sich eintragen.
- Die Werte je Port gibt es auf Wunsch auch als Statusvariablen.
- CPU-Auslastung, sofern der Switch sie nach dem Standard (RFC 2790) liefert.
- Optional Herstellerwerte für HP/Aruba, Aruba CX, Cisco und MikroTik: CPU-Auslastung, Zustand der Lüfter und PoE-Leistung je Port in Watt.

Das Modul nutzt SNMP in der Version 2c und die herstellerunabhängigen Standardwerte (RFC). Werte aus dem eigenen Bereich eines Herstellers fragt es nur mit der Option „Herstellerwerte“ ab. Es braucht weder die PHP-Erweiterung `snmp` noch zusätzliche Programme. Werte, die ein Switch nicht liefert, erscheinen nicht.

## 2. Voraussetzungen

- Symcon ab Version 8.1
- Verwaltbarer Switch mit eingeschaltetem SNMP v2c und einer Lese-Community
- Zum Schalten zusätzlich eine Schreib-Community
- Symcon muss den Switch per UDP (Standard: Port 161) erreichen. Ist am Switch eine Liste erlaubter Adressen eingerichtet, gehört die Adresse von Symcon hinein.

> [!IMPORTANT]
> SNMP v2c überträgt Communitys unverschlüsselt. Verwenden Sie eigene Namen statt `public` und `private` und betreiben Sie die Verwaltung des Switches in einem vertrauenswürdigen Netz.

## 3. Software-Installation

Über den Module Store das Modul `Netzwerk-Switch` installieren: Im Module Store nach „Netzwerk-Switch“ suchen (vollständiger Name) und das Modul hinzufügen.

![Module Store](imgs/install.png)

## 4. Einrichten der Instanzen in Symcon

Unter „Instanz hinzufügen“ ist das Modul `Netzwerk-Switch` über den Schnellfilter zu finden. Für jeden Switch wird eine Instanz angelegt. Eine automatische Suche gibt es nicht, weil sie das ganze Netz per SNMP abfragen müsste.

![Instanz hinzufügen](imgs/create.png)

![Instanzkonfiguration](imgs/config.png)

| Eigenschaft | Name | Typ | Standardwert | Beschreibung |
| ----------- | ---- | --- | ------------ | ------------ |
| Host | `Host` | string | | IP-Adresse oder Hostname des Switches |
| UDP-Port | `Port` | integer | `161` | Port des SNMP-Dienstes |
| Abfrageintervall | `Interval` | integer | `60` | Abstand der Abfragen in Sekunden, `0` = aus, sonst mindestens `10` |
| Lese-Community | `ReadCommunity` | string | | Community mit Leserecht |
| Schreib-Community | `WriteCommunity` | string | | Community mit Schreibrecht, leer = nur lesen |
| Herstellerwerte | `VendorValues` | boolean | `false` | CPU-Auslastung, Lüfter und PoE-Leistung je Port. Den Hersteller erkennt das Modul selbst und zeigt ihn im Formular an, siehe [Herstellerwerte](#herstellerwerte) |
| Link je Port als Variablen | `PortLink` | boolean | `false` | Variable „Port n Verbindung“ |
| Geschwindigkeit je Port als Variablen | `PortSpeed` | boolean | `false` | Variable „Port n Geschwindigkeit“ (ausgehandelte Verbindungsgeschwindigkeit) |
| PoE-Leistung je Port als Variablen | `PortPoe` | boolean | `false` | Variable „Port n PoE-Leistung“, benötigt die Herstellerwerte |
| Empfangs- und Senderate je Port als Variablen | `PortTraffic` | boolean | `false` | Variablen „Port n Empfangsrate“ und „Port n Senderate“ |
| Schalter „Port aktiv“ je Port als Variablen | `PortSwitch` | boolean | `false` | Variable „Port n aktiv“, wird auch zum Schalten in der Kachel benötigt |
| Schalter „PoE“ je Port als Variablen | `PortPoeSwitch` | boolean | `false` | Variable „Port n PoE“, wird auch zum Schalten in der Kachel benötigt |
| Geschützte Ports | `ProtectedPorts` | string | | Portnummern, durch Komma getrennt (z. B. `11, 39`). Port und PoE lassen sich dort nicht abschalten |

Die Optionen von „Geschwindigkeit je Port“ bis „Schalter „PoE“ je Port“ stehen im Formular im Panel „Zusätzliche Statusvariablen“.

Im Panel „Namen der Port-Variablen“ (siehe [Namen der Port-Variablen](#namen-der-port-variablen)):

| Eigenschaft | Name | Typ | Standardwert | Beschreibung |
| ----------- | ---- | --- | ------------ | ------------ |
| Variablen automatisch umbenennen | `RenameVariables` | boolean | `false` | Vorhandene Port-Variablen folgen bei jeder Abfrage dem Portnamen des Switches und diesen Einstellungen. Selbst vergebene Variablennamen werden überschrieben |
| Präfix | `NamePrefix` | string | | Text vor dem Namen, Leerzeichen am Ende mit eingeben |
| Portnummer voranstellen | `NameNumber` | boolean | `false` | Nummer vor dem Portnamen |
| Typ hinten anstellen | `NameType` | boolean | `true` | Inhalt der Variable hinter dem Portnamen, z. B. `PoE` oder `Verbindung` |
| Typ „aktiv“ weglassen | `NameOmitActive` | boolean | `true` | Der Schalter „Port aktiv“ heißt nur wie der Port |
| Suffix | `NameSuffix` | string | | Text hinter dem Namen, Leerzeichen am Anfang mit eingeben |

> [!CAUTION]
> Das Abwählen einer Option löscht ihre Variablen einschließlich der archivierten Werte.

Unter dem Feld „Geschützte Ports“ steht, an welchem Port Symcon erkannt wurde. Die Erkennung nutzt die Adresstabellen des Switches. Sie gelingt nicht, wenn zwischen Symcon und dem Switch ein Router oder eine Adressumsetzung (z. B. Docker mit Bridge-Netz) liegt.

> [!WARNING]
> Wurde der Port nicht erkannt, ist er auch nicht geschützt. Tragen Sie dann den Port zu Symcon sowie die Verbindungen zu Routern und anderen Switches selbst unter „Geschützte Ports“ ein.

### Herstellerwerte

| Hersteller | CPU-Auslastung | Lüfter | PoE-Leistung je Port |
| ---------- | -------------- | ------ | -------------------- |
| HP/Aruba | ja | ja | ja |
| Aruba CX | ja | ja | ja |
| Cisco (IOS, IOS XE) | ja | ja | ja |
| MikroTik | nach dem Standard, auch ohne diese Option | nein | ja, dazu der PoE-Zustand |

Bei anderen Herstellern fragt das Modul nichts zusätzlich ab. Dazu gehören auch die Cisco-Serien für kleine Unternehmen (z. B. SG und CBS), sie verwenden andere Werte. An MikroTik-Geräten lässt sich PoE mit dem Modul nicht schalten, sondern nur anzeigen.

> [!NOTE]
> Die Herstellerwerte sind nach den MIB-Dateien der Hersteller umgesetzt. Geprüft sind sie nur für HP/Aruba (Aruba 2930F), für Aruba CX, Cisco und MikroTik noch an keinem echten Gerät. Rückmeldungen im Forum mit einer Datei aus „Testdaten sammeln“ helfen, sie zu bestätigen oder zu berichtigen.

### Testdaten sammeln

Der Knopf „Testdaten sammeln“ im Formular liest die Rohwerte des Switches und bietet sie als JSON-Datei zum Download an, z. B. für Fehlermeldungen im Forum. Herstellerwerte sind nur enthalten, wenn die Option „Herstellerwerte“ eingeschaltet und gespeichert ist.

- Nicht enthalten sind Communitys, Host sowie die ARP- und die MAC-Tabelle des Switches.
- Name und Standort des Switches, Portnamen und selbst vergebene Namen von Schnittstellen sind durch Platzhalter ersetzt.
- Enthalten bleiben Modell und Firmware (Beschreibung des Switches), Zustand und Zählerstände der Ports und der Port, an dem Symcon hängt.

Sehen Sie die Datei vor dem Veröffentlichen kurz durch.

Beispiel per Skript:

```php
IPS_SetProperty(12345, 'ProtectedPorts', '11, 39');
IPS_SetProperty(12345, 'PortSwitch', true);
IPS_ApplyChanges(12345);
```

**Status der Instanz:**

| Code | Bedeutung |
| ---- | --------- |
| 102 | Aktiv, der Switch antwortet |
| 104 | Inaktiv, kein Host eingetragen |
| 106 | StandBy: Dieses System ist der Slave einer Spiegelung und sendet nichts an den Switch |
| 201 | Switch nicht erreichbar. Die Abfrage läuft im eingestellten Abstand weiter |
| 202 | Lese-Community fehlt |

Auf eine falsche Community antwortet ein Switch nicht. Er erscheint dann ebenfalls als nicht erreichbar.

## 5. Statusvariablen

Die Variablen entstehen mit der ersten erfolgreichen Abfrage, aber nur für Werte, die der Switch liefert.

| Name | Ident | Typ | Beschreibung |
| ---- | ----- | --- | ------------ |
| Verbindungszustand | `Reachable` | boolean | Antwortet der Switch? |
| Läuft seit | `RunningSince` | integer | Zeitpunkt des letzten Starts. Der Zähler des Switches beginnt nach 497 Tagen von vorn, der Zeitpunkt springt dann |
| Systemname | `SystemName` | string | Name des Switches |
| Gerät und Firmware | `Firmware` | string | Beschreibung laut Switch |
| Ports verbunden | `PortsUp` | integer | Anzahl der Ports mit Verbindung |
| PoE-Leistung | `PoePower` | integer | Abgegebene Leistung in Watt |
| PoE-Leistung gesamt | `PoeTotal` | integer | Verfügbare Leistung in Watt |
| CPU-Auslastung | `CpuUtil` | integer | In Prozent, wenn der Switch sie nach dem Standard liefert oder mit Herstellerwerten |
| Lüfter n | `Fan<n>` | integer | `0` Fehler, `1` entfernt, `2` aus, `3` zu langsam, `4` zu schnell, `5` in Ordnung, `6` Maximum, `7` Warnung, nur mit Herstellerwerten |

Je Port, wenn die Option gewählt ist:

| Name | Ident | Typ | Beschreibung |
| ---- | ----- | --- | ------------ |
| Port n Verbindung | `Port<n>Link` | boolean | Verbindung vorhanden |
| Port n Geschwindigkeit | `Port<n>Speed` | integer | Ausgehandelte Verbindungsgeschwindigkeit in Mbit/s, `0` ohne Verbindung. Anzeige als Text in den Farben der Kachel: grau `Keine Verbindung`, gelb `10 Mbit/s` und `100 Mbit/s`, grün ab `1 Gbit/s` |
| Port n Empfangsrate | `Port<n>Rx` | float | In Mbit/s, Mittelwert seit der vorherigen Abfrage |
| Port n Senderate | `Port<n>Tx` | float | In Mbit/s, Mittelwert seit der vorherigen Abfrage |
| Port n aktiv | `Port<n>Enable` | boolean | Schaltbar mit Schreib-Community |
| Port n PoE | `Port<n>PoeEnable` | boolean | Schaltbar mit Schreib-Community, nur an Ports mit PoE |
| Port n PoE-Leistung | `Port<n>Poe` | float | In Watt, nur mit Herstellerwerten |

#### Namen der Port-Variablen

Port-Variablen heißen beim Anlegen wie der Port im Switch. Den Aufbau legen Sie im Panel „Namen der Port-Variablen“ fest: Präfix, Nummer, Portname, Typ, Suffix. Beispiele für Port 7 mit dem Portnamen `Kamera` (Schalter „Port aktiv“ und „PoE“):

| Einstellung | Mit Portname | Ohne Portname |
| ----------- | ------------ | ------------- |
| Standard | `Kamera`, `Kamera PoE` | `Port 7`, `Port 7 PoE` |
| Portnummer voranstellen | `7 Kamera`, `7 Kamera PoE` | `Port 7`, `Port 7 PoE` |
| Präfix `Port` mit Leerzeichen, Portnummer voranstellen | `Port 7 Kamera`, `Port 7 Kamera PoE` | `Port 7`, `Port 7 PoE` |
| Typ „aktiv“ nicht weglassen | `Kamera aktiv`, `Kamera PoE` | `Port 7 aktiv`, `Port 7 PoE` |
| Typ nicht anstellen | `Kamera`, `Kamera` | `Port 7`, `Port 7 PoE` |

Nach dem Anlegen gehört der Name Ihnen und wird nicht mehr geändert.

Mit der Option „Variablen automatisch umbenennen“ gleicht das Modul die Namen aller Port-Variablen bei jeder Abfrage mit dem Portnamen im Switch und den Einstellungen im Panel ab: Heißt der Port dort später `Garten`, wird aus `Kamera PoE` der Name `Garten PoE`. Das gilt auch für Variablen, die Sie selbst umbenannt haben: Ihr eigener Name wird überschrieben. Ist die Option aus, ändert das Modul keinen Namen.

## 6. Visualisierung

### Kachel Visualisierung

Die Instanz bringt eine eigene Kachel mit (ab Symcon 9.1 auch maximiert als Vollbild). Sie zeigt alle Ports, auch wenn keine Variablen je Port angelegt sind. Der Inhalt passt sich der Größe der Kachel an:

- **Sehr klein:** Anzahl der verbundenen Ports.
- **Kompakt:** Kopfzeile mit Verbindungszustand, verbundenen Ports und PoE-Leistung sowie die Frontansicht des Switches.
- **Groß:** Zusätzlich Portnamen und eine Liste der verbundenen und der deaktivierten Ports mit Geschwindigkeit, Raten und PoE.

Bei mehr als 24 Ports ist die Frontansicht dichter: In kleinen Kacheln zeigt sie nur Buchse und Nummer, in breiten Kacheln zwei Reihen mit den ungeraden Ports oben und den geraden unten. Die Namen stehen dann in der Liste.

| 1 × 1 | 3 × 2 |
| :---: | :---: |
| ![Kachel 1 × 1](imgs/tile_instance_1x1.png) | ![Kachel 3 × 2](imgs/tile_instance_3x2.png) |

![Kachel 7 × 4](imgs/tile_instance_7x4.png)

Mit Herstellerwerten zeigt die Kachel die PoE-Leistung je Port in Watt, sonst den PoE-Zustand mit Klasse. Die CPU-Auslastung erscheint, sobald der Switch sie liefert. Ein Lüfter, der nicht in Ordnung ist, erscheint in der Kopfzeile.

| Anzeige | Bedeutung |
| ------- | --------- |
| Grün | Verbunden mit mindestens 1 Gbit/s oder Geschwindigkeit nicht bekannt |
| Gelb | Verbunden, aber nur mit 10 oder 100 Mbit/s oder im Halbduplex |
| Grau | Keine Verbindung |
| Abgeblendet | Port deaktiviert |

Fährt man mit der Maus über einen Port, erscheinen seine Details. Ein Klick öffnet das Port-Fenster mit denselben Angaben und den Schaltflächen für Port und PoE, jeweils mit Sicherheitsabfrage. Die Schaltflächen für Port und PoE gibt es nur, wenn die Schalter als Variablen angelegt sind und eine Schreib-Community eingetragen ist. `PoE neu starten` braucht nur die Schreib-Community.

![Port-Fenster](imgs/tile_dialog.png)

### WebFront Visualisierung

Im klassischen WebFront erscheinen die Statusvariablen, die Schalter sind bedienbar. Die eigene Kachel steht dort nicht zur Verfügung. Die Symbole der Variablen sind Font-Awesome-Symbole, die das klassische WebFront nicht anzeigt.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

Alle Funktionen außer `NETSW_CollectTestData` liefern bei Erfolg `true`. Im Fehlerfall geben sie eine Meldung aus und liefern `false`. Portnummern sind die Nummern aus der Kachel.

Nach dem Schalten liest das Modul den Zustand vom Switch zurück. `true` bedeutet also, dass der Switch den neuen Zustand bestätigt hat. Ein Schaltbefehl wird nie automatisch wiederholt; nur beim Neustart von PoE wird das Wiedereinschalten ein zweites Mal versucht.

```php
bool NETSW_Update(integer $InstanzID);
```

Fragt alle Werte sofort ab. Läuft gerade eine andere Anfrage, wartet die Funktion bis zu 8 Sekunden. Ist der Switch dann noch beschäftigt, gibt sie eine Meldung aus und liefert `false`.

```php
string NETSW_CollectTestData(integer $InstanzID);
```

Liefert die Rohwerte des Switches ohne persönliche Angaben als Data-URL (JSON, Base64), siehe [Testdaten sammeln](#testdaten-sammeln). Im Fehlerfall `false`.

```php
bool NETSW_SetPortEnabled(integer $InstanzID, integer $Port, bool $Enable);
```

Schaltet den Port ein (`true`) oder aus (`false`). Geschützte Ports lassen sich nur einschalten.

```php
bool NETSW_SetPortPoe(integer $InstanzID, integer $Port, bool $Enable);
```

Schaltet PoE am Port ein (`true`) oder aus (`false`). An geschützten Ports lässt sich PoE nur einschalten.

```php
bool NETSW_RecoverPoe(integer $InstanzID, integer $Port);
```

Schaltet PoE am Port aus und nach 3 Sekunden wieder ein. Nicht an geschützten Ports und nicht, wenn PoE dort ausgeschaltet ist.

Beispiel:

```php
// Kamera an Port 7 neu starten
NETSW_RecoverPoe(12345, 7);
```

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Zusätzlich gibt es eigene Aktionen mit der Instanz als Ziel, auch ohne Variablen je Port:

- `Port aktivieren oder deaktivieren` (Port, an/aus)
- `PoE eines Ports schalten` (Port, an/aus)
- `PoE eines Ports neu starten` (Port)

## 9. Anhang

### 1. GUID der Module

| Modul | Typ | Präfix | GUID |
| ----- | --- | ------ | ---- |
| Netzwerk-Switch | Gerät | NETSW | {30B6FE3E-A436-28B5-C641-7E7A8AF8DE57} |

### 2. Changelog

**Version 0.10:**

- Erste Version

### 3. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:

PayPal:  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)

Wunschliste:  
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)

## 10. Lizenz

[Custom NC-SA](LICENSE)

## 11. Rechtliche Hinweise

Diese Library ist ein privates, unabhängiges Projekt. Es besteht keine Verbindung zu Hewlett Packard Enterprise, HP, Aruba, Cisco oder MikroTik. Die Library wird von diesen Unternehmen weder unterstützt noch geprüft oder freigegeben.

Die Kenntnisse über die abgefragten Werte stammen aus den veröffentlichten RFCs und den MIB-Dateien der Hersteller.

HP, HPE, Aruba, Cisco, IOS und MikroTik sind Marken bzw. eingetragene Marken ihrer jeweiligen Inhaber. Sie werden hier nur verwendet, um kompatible Geräte zu bezeichnen.
