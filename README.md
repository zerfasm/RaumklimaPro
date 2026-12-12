# Heizungssteuerung für IP-Symcon

Raumweise Heizungssteuerung mit Wandthermostat und beliebig vielen Stellantrieben.
Ab IP-Symcon 7.1 (Kachel-Visualisierung mit HTML-SDK). Version 1.3.

Autor: Zerfasm

## Inhalt

| Modul | Präfix | Anzahl | Aufgabe |
| --- | --- | --- | --- |
| Heizung Zentrale | `HZZ` | 1 pro Haus | Hausmodus, Urlaub, Feiertage, Standardtemperaturen, Anwesenheit, Sommerabschaltung |
| Heizung Raum | `HZR` | 1 pro Raum | Wochenpläne, 7 Heizmodi, Rangfolge, Fenster, Override, Boost, eigene Kachel |

## Installation

1. Ordner `SymconHeizung` in das Modulverzeichnis von Symcon kopieren
   (Linux: `/var/lib/symcon/modules/`, Windows: `C:\ProgramData\Symcon\modules\`)
   und den Symcon-Dienst neu starten. Alternativ den Ordner in ein Git-Repository legen
   und im Module Control über dessen URL hinzufügen.
2. Eine Instanz **Heizung Zentrale** anlegen, Bundesland wählen, übernehmen.
3. Pro Raum eine Instanz **Heizung Raum** anlegen und konfigurieren (siehe unten).
   Der Instanzname ist der Raumname in der Kachel.
4. In der Kachel-Visualisierung die Raum-Instanz als Kachel hinzufügen.

## Raum konfigurieren

| Feld | Pflicht | Beispiel Homematic IP | Beispiel KNX |
| --- | --- | --- | --- |
| Ist-Temperatur | ja | `ACTUAL_TEMPERATURE` des Wandthermostats | Ist-Temperatur-Objekt |
| Solltemperatur schreiben an | ja | `SET_POINT_TEMPERATURE` des Wandthermostats | Sollwert-Objekt des Raumtemperaturreglers |
| Rückmeldung Solltemperatur | nein | leer (= erstes Ziel) | Sollwert-Status-Objekt |
| Stellantriebe | nein | `LEVEL` je Heizkörperthermostat bzw. Kanal des Fußbodenaktors | Stellgröße in % |
| Fensterkontakte | nein | `STATE` (SWDO) bzw. `WINDOW_STATE` (Drehgriff) | Binärobjekt |
| Boost-Schalter | nein | `BOOST_MODE` | – |

Wichtig:

- **Geräteeigene Wochenprogramme abschalten** (Thermostat auf "Manuell"), sonst überschreibt das Gerät die Werte von Symcon.
- **Fensterkontakt nur an einer Stelle auswerten.** Ist der Kontakt direkt mit dem Thermostat verknüpft, senkt das Gerät schon selbst ab. Dann den Kontakt hier nur eintragen, wenn die Geräteverknüpfung entfernt wird.
- Ventilwerte von 0 bis 1 (z. B. Homematic IP) werden automatisch in Prozent umgerechnet.
- Integer-Fensterkontakte: 0 = zu, 1 = gekippt, 2 = offen. Gekippt zählt standardmäßig als offen.

## Heizmodi

| Nr. | Modus | Standard |
| --- | --- | --- |
| 0 | Aus | Sollwert "Aus" (Standard 5 °C) |
| 1 | Frostschutz | 7 °C |
| 2 | Abwesend | 16 °C |
| 3 | Eco | 18 °C |
| 4 | Nacht | 17 °C |
| 5 | Komfort | 21 °C |
| 6 | Boost | Sollwert 30 °C für 30 min, danach zurück |

Die Temperaturen sind pro Raum einstellbar (Variablen `Temperatur …` oder direkt in der Kachel), ein- und ausblendbar über den Anzeige-Schalter „Temperaturen je Modus“.
Neue Räume übernehmen die Standardwerte der Zentrale.

## Rangfolge

Die erste zutreffende Regel bestimmt den Modus, die Variable **Grund** zeigt welche:

1. Fenster offen (nach Verzug) → Frostschutz
2. Hausmodus Aus oder Sommerabschaltung → Aus
3. Boost läuft → Boost
4. Manueller Override → gewünschte Temperatur bis zum nächsten Schaltpunkt (oder feste Dauer)
5. Hausmodus Urlaub → Frostschutz, Abwesend → Abwesend
6. Fest gewählte Betriebsart des Raums
7. Wochenplan (normal oder Feiertag), optional Komfort → Eco ohne Bewegung

Zusätzlich gilt immer die Sicherheits-Frostgrenze (Standard 5 °C).

Ein Override entsteht, wenn jemand die Solltemperatur in der Visualisierung ändert oder am
Thermostat dreht. Das eigene Echo nach einem Schreibvorgang wird dabei nicht als Eingriff gewertet.

## Anzeige-Schalter

Welche Werte angezeigt werden, legst du **hausweit in der Zentrale** fest (Schalter `… anzeigen`
für Ist, Soll, Ventil, Fenster, Wochenpläne, nächste Schaltungen und Temperaturen je Modus, Standard: alle an).
Jeder Raum hat pro Schalter die Variable `Anzeige …` mit **wie Zentrale** (Standard), **an** oder **aus**.
So reicht eine Änderung in der Zentrale für alle Räume, und einzelne Räume weichen nur bei Bedarf ab.
In der Kachel stellst du das unter ⚙ ein. Ausgeblendete Werte werden auch im WebFront versteckt.

In der Kachel und im Objektbaum stehen die Wochenpläne direkt unter der Zeile **Grund**.

## Wochenpläne und Feiertage

Unter jedem Raum liegen zwei Wochenplan-Ereignisse: **Wochenplan normal** (Mo–Fr, Sa, So)
und **Wochenplan Feiertag** (ein Tagesprofil). Beide sind in der Visualisierung bearbeitbar.
Die Feiertage berechnet die Zentrale ohne Internet für das gewählte Bundesland, dazu kommen eigene Tage.
Mit **Feiertag wie Sonntag** gilt an Feiertagen der Sonntag des Normalplans.

## Annahmen dieser Version

- Variante A: Das Thermostat regelt das Ventil selbst, Symcon schreibt nur die Solltemperatur.
  Eine eigene PI-Regelung für Schaltaktoren ist nicht enthalten.
- Der 7. Modus ist Frostschutz.
- Der Feiertagsplan ist ein Tagesprofil, kein zweiter vollständiger Wochenplan.
- Feiertage nur für Deutschland. Fronleichnam in Teilen von Sachsen und Thüringen sowie
  Mariä Himmelfahrt in Teilen Bayerns sind nicht enthalten (bei Bedarf als eigener Feiertag eintragen).
- Die Störungsüberwachung der Stellantriebe ist standardmäßig aus, weil manche Systeme nur bei Änderung senden.

## Änderungen

| Version | Änderung |
| --- | --- |
| 1.3 | Autor auf Zerfasm gesetzt. |
| 1.2 | Neuer Anzeige-Schalter „Temperaturen je Modus“ (Zentrale und Raum). Die Temperaturen stehen bei eingeschaltetem Schalter direkt in der Kachel statt nur unter ⚙. |
| 1.1 | Anzeige-Schalter hausweit in der Zentrale, Raum wählt „wie Zentrale / an / aus“. Die alten Raum-Schalter aus 1.0 werden beim Update automatisch entfernt. Wochenpläne stehen unter „Grund“. |
| 1.0 | Erste Version |

## Funktionen für Skripte

| Funktion | Zweck |
| --- | --- |
| `HZR_Update(int $id)` | Raum neu berechnen |
| `HZR_ResetSchedules(int $id)` | Beide Wochenpläne auf Standard |
| `HZR_SetModeTemperatures(int $id, string $json)` | Temperaturen setzen, z. B. `{"5":21.5}` |
| `HZR_GetState(int $id)` | Kurzstatus als JSON |
| `HZZ_NotifyRooms(int $id)` | Alle Räume neu berechnen |
| `HZZ_GetHolidayName(int $id, int $timestamp)` | Feiertagsname oder Leerstring |
| `HZZ_ApplyDefaultsToRooms(int $id)` | Standardtemperaturen auf alle Räume |

Hausmodus und Urlaub setzt man per `RequestAction` auf die Variablen der Zentrale.
