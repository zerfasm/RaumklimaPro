# Raumklima Pro für IP-Symcon

Einzelraum-Heizungssteuerung für Homematic und Homematic IP über eine RaspberryMatic/CCU, mit eigener Kachel für die Tile-Visualisierung (Stil „Variante E“).

Version 0.1, erster Stand. Noch nicht auf einer echten Anlage getestet, bitte zuerst mit einem Raum ausprobieren.

## Voraussetzungen

- IP-Symcon 7.1 oder neuer (HTML-SDK für die Kachel)
- HomeMatic-Socket zur RaspberryMatic, mit BidCos-RF für Homematic und HmIP-RF für Homematic IP
- Die Geräte sind in Symcon bereits als HomeMatic-Geräteinstanzen angelegt

## Installation

1. Den Ordner `RaumklimaPro` (mit `library.json`) nach `/var/lib/symcon/modules/` bzw. `C:\ProgramData\Symcon\modules\` kopieren, oder ihn in ein Git-Repository legen und unter **Module › Hinzufügen** die URL eintragen.
2. Eine Instanz **Raumklima Zentrale** anlegen und dort deine Anwesenheitsvariable, die Außentemperatur und das Bundesland eintragen.
3. Je Raum eine Instanz **Raumklima Pro** anlegen:
   - unter **Geräte** die Stellantriebe und Wandthermostate wählen (ein Kanal des Geräts genügt) und den Wandthermostat als „führend“ markieren
   - die Fensterkontakte eintragen, Drehgriffe als „Drehgriff“
   - unter **Grenzen und Zentrale** die Zentrale auswählen
4. Unter der Raum-Instanz liegt jetzt ein Wochenplan „Standard“. Dort stellst du die Schaltzeiten ein.
5. In der Kachelvisualisierung die Raum-Instanz als Kachel hinzufügen.

## Was das Modul macht

**Rangfolge** (die erste zutreffende Stufe gilt):

1. Aus von Hand
2. Fenster offen oder Lüftung angefordert
3. Sommerbetrieb
4. Boost
5. Handänderung
6. Urlaub
7. Abwesend
8. Nachtabsenkung
9. Wochenplan (mit lernendem Vorheizen)

Der Frostschutz gilt als Untergrenze für alle Stufen außer „Aus“.

**Homematic IP:** Das Modul schreibt `SET_POINT_TEMPERATURE` und setzt bei Bedarf `CONTROL_MODE = 1` (Manu). Die Ventilposition liest es aus `LEVEL`.

**Homematic:** Das Modul schreibt `MANU_MODE` (Manu-Modus und Wert in einem Befehl) bzw. `SET_TEMPERATURE`. Die Ventilposition liest es aus `VALVE_STATE`.

**Funk:** Gesendet wird nur bei echter Änderung, mit Mindestabstand pro Gerät. Ist in der Zentrale eine Duty-Cycle-Variable hinterlegt, hält das Modul Befehle oberhalb der eingestellten Grenze zurück.

**Handbedienung am Thermostat:** Eine Änderung direkt am Gerät gilt als Handänderung und wird an die übrigen Geräte im Raum verteilt. Bei „Manuelle Bedienung gesperrt“ setzt das Modul den Wert zurück.

## PHP-Befehle

| Befehl | Wirkung |
| --- | --- |
| `RKP_SetMode($id, $modus)` | 0 Aus, 1 Komfort, 2 Eco, 3 Abwesend, 4 Boost |
| `RKP_SetTargetTemperature($id, 21.5)` | Sollwert von Hand |
| `RKP_StartBoost($id, 30)` | Boost für 30 Minuten |
| `RKP_BackToSchedule($id)` | Handänderung und Boost beenden |
| `RKP_SetWindowMonitoring($id, true)` | Fensterüberwachung schalten |
| `RKP_SetAway($id, true)` / `RKP_SetNightSetback($id, true)` | Schalter wie in AHC |
| `RKP_GetState($id)` | Zustand als Array |
| `RKZ_SetHouseAway($id, true)` | ganzes Haus abwesend |
| `RKZ_SetVacation($id, $von, $bis)` / `RKZ_CancelVacation($id)` | Urlaub |

## Erster Test (Checkliste)

1. In der Konfiguration des Raums unter „Erkannte Geräte“ nachsehen: Werden Typ, Ventil und Zustand richtig angezeigt?
2. Mit **Test: Sollwert senden** prüfen, ob alle Thermostate den Wert übernehmen und im Manu-Modus stehen.
3. Ein Fenster öffnen: Nach der Verzögerung sollte die Kachel „Fenster offen“ anzeigen und die Thermostate auf die Fenster-Temperatur gehen.
4. Am Thermostat von Hand drehen: Die Kachel sollte „Handänderung“ zeigen, und die anderen Geräte sollten folgen.
5. In der Zentrale „Test: niemand da“ simulieren, indem du die Anwesenheitsvariable umschaltest.

Fehler und Meldungen stehen im Meldungen-Log und in der Debug-Ausgabe der Instanz.
