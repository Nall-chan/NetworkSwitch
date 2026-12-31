@.claude-rules/symcon-module-rules.md
@STATUS.md

# Diese Library: NetworkSwitch

- Diese Library bindet Netzwerk-Switches per SNMP an die Software Symcon an: Ports, PoE und Gerätewerte lesen, Ports und PoE schalten, mit eigener Kachel.
- SNMP spricht die Library selbst in reinem PHP, ohne die PHP-Erweiterung `snmp` und ohne externe Programme.
- Der Kern nutzt nur Standard-OIDs nach RFC. Herstellerwerte sind eine abschaltbare Option, der Hersteller wird an sysObjectID erkannt (`libs/Vendors.php`, je Hersteller eine eigene Klasse auf Basis von `libs/VendorMib.php`: HP/Aruba, Aruba CX, Cisco IOS/IOS XE, MikroTik).
- Der vollständige Auftrag steht lokal in `docs/auftrag-modul-switch.md` (nicht eingecheckt). Vor der Arbeit am Modul lesen.
