# Heizungssteuerung für IP-Symcon

Raumweise Heizungssteuerung mit Wandthermostat und beliebig vielen Stellantrieben.
Ab IP-Symcon 7.1 (Kachel-Visualisierung mit HTML-SDK). Version 1.9.1.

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

### Klassisches Homematic (z. B. Wandthermostat HM-TC-IT-WM-W-EU)

1. Im Raum unter **Homematic (klassisch)** die Instanz des Thermostats wählen, und zwar den **Kanal mit „Soll Temperatur“** (beim Wandthermostat Kanal 2).
2. Fertig für Ist, Luftfeuchte, Soll, Betriebsmodus, Boost und „Fenster offen“: Diese Variablen werden automatisch erkannt. Die Felder unter „Wandthermostat“ bleiben leer.
3. Symcon sendet die Solltemperatur als **MANU_MODE**. Das Gerät steht damit auf „Manu“ und folgt nicht seinem eigenen Wochenprogramm. Springt es trotzdem auf Auto oder Party, setzt Symcon es sofort zurück auf Manu mit dem richtigen Sollwert.
4. **Boost** in der Kachel sendet BOOST_MODE an das Gerät. Die Dauer stellst du am Gerät ein (Werkseinstellung 5 min). Der Status zeigt die Restzeit aus „Boost Status“, z. B. „Boost (am Gerät, noch 4 min)“. Ein Boost per Taste am Gerät wird ebenso erkannt. Danach sendet Symcon wieder den Plan-Sollwert.
5. Ventile: Die „Ventilöffnung“ (VALVE_STATE) jedes Heizkörperthermostats HM-CC-RT-DN unter **Stellantriebe** eintragen.
6. An das Heizkörperthermostat (HM-CC-RT-DN) schreibt Symcon nichts, wenn es mit dem Wandthermostat verknüpft ist. Seine „Soll Temperatur“ und seinen „Betriebsmodus“ nicht unter „Solltemperatur schreiben an“ eintragen.
7. Fenster: „Fenster offen vom Thermostat übernehmen“ (Haken, ab Werk an) und/oder die Kontakte unter **Fensterkontakte** eintragen. Beides zusammen ist erlaubt und am sichersten: Der Kontakt meldet direkt, das Thermostat dient als Rückfall. Ein offener Melder reicht.

Hat die gewählte Instanz keine „Soll Temperatur“, zeigt die Instanz einen Fehler (Code 201).

### Andere Systeme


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

Die Temperaturen sind pro Raum einstellbar (Variablen `Temperatur …` oder direkt in der Kachel), ein- und ausblendbar über den Sammelschalter „Einstellungen anzeigen“.
Neue Räume übernehmen die Standardwerte der Zentrale.

## Rangfolge

Die erste zutreffende Regel bestimmt den Modus. Die Zeile **Status** zeigt Modus und Grund zusammen, z. B. „Komfort (Wochenplan)“, „Komfort (Manuell 22,5 °C bis 22:00)“ oder „Frostschutz (Fenster offen seit 18:42)“:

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

Jeder Raum hat eigene Schalter an/aus, die Variablen im WebFront und in der Kachel ein- und ausblenden:
Ist-Temperatur, Luftfeuchte, Solltemperatur, Ventilposition, Fensterstatus, Wochenpläne, Nächste Schaltung, Störung, „Override aktiv bis“ und Schaltprotokoll.
„Override aktiv bis“ und das Schaltprotokoll sind ab Werk ausgeblendet. Beide arbeiten trotzdem weiter.

**Ventilposition** zeigt bei mehreren Stellantrieben alle Werte hintereinander in der eingestellten Reihenfolge, z. B. „3 % / 20 % / 15 %“.

**Nächste Schaltung** zeigt nur die eine nächste Umschaltung mit Uhrzeit, z. B. „22:00 → Nacht (19,0 °C)“, an einem anderen Tag mit Wochentag („Mo 06:00 → Komfort (21,0 °C)“).

**Schaltprotokoll** hält jede tatsächlich ausgeführte Umschaltung fest: Zeit, Modus, Soll und Grund (Plan, Fenster, Handverstellung, Boost, Neustart …). Gespeichert werden die letzten 50, angezeigt die letzten 20.

Der Sammelschalter **Einstellungen anzeigen** blendet die fünf Modus-Temperaturen, den Schalter **Feiertag wie Sonntag** **und alle anderen
Anzeige-Schalter** gemeinsam aus und ein. Nur er bleibt immer sichtbar, damit du jederzeit zurückkommst.
Ausgeblendete Variablen laufen weiter, eine Störung wird also weiter erkannt.

Die Zentrale hat keine Anzeige-Schalter.

In der Kachel und im Objektbaum stehen die Wochenpläne direkt unter der Zeile **Status**.

**Betriebsart und Status:** Die Betriebsart ist deine Wahl (Auto oder ein fester Modus). Der Status zeigt, was nach der Rangfolge wirklich gilt und warum. Die Einzelvariablen „Aktiver Modus“ (Zahl) und „Grund“ bleiben für Skripte und Archiv erhalten, sind aber ausgeblendet.

## Wiederanlauf nach Ausfall oder Neustart

Damit nach einem Neustart von Symcon oder einem Ausfall der Zentrale kein alter, zu niedriger Wert stehen bleibt:

- Der Raum merkt sich keine Schaltpunkte, er berechnet den Modus immer aus Plan und Uhrzeit. Verpasste Schaltpunkte gehen nicht verloren.
- Nach jedem Start sendet jeder Raum seinen Sollwert einmal fest an alle Geräte, ohne Vergleich.
- 5 Minuten Schonfrist nach dem Start: Meldet ein Gerät einen anderen Wert, gilt das nicht als Drehen von Hand. Der berechnete Sollwert wird erneut gesendet. Wer in diesen 5 Minuten am Thermostat dreht, muss das danach also wiederholen.
- Jeder Raum speichert die letzten Einstellungen der Zentrale (Hausmodus, Bundesland, eigene Feiertage, Urlaubsende). Fehlt die Zentrale, rechnet er damit weiter, Feiertage und Urlaubsende eingeschlossen.
- Kommt die Zentrale zurück, senden alle Räume ihren Sollwert erneut fest.
- Jede Minute wird geprüft, ob der Sollwert am Gerät stimmt. Alle 15 Minuten wird zusätzlich ein Wert neu gesendet, den das Gerät seit dem letzten Senden nie bestätigt hat.

## Hausübersicht, Erreichbarkeit, Anwesenheit

- **Hausübersicht:** Die Zentrale hat eine eigene Kachel mit allen Räumen. Ein Klick auf einen Raum öffnet dessen Kachel.
- **Geräte-Erreichbarkeit:** Überwacht werden Ist-Temperatur (Thermostat), alle Stellantriebe und Fensterkontakte. Meldet eines länger nichts als eingestellt (Zentrale, ab Werk 120 min), steht unter „Störung“ der Gerätename und seit wann. Melden Fensterkontakte bei dir seltener, die Zeit erhöhen. Der Raum regelt bei einer Störung normal weiter.
- **Anwesenheit:** Mit „Niemand da → Abwesend“ schaltet die Zentrale erst nach „Abwesend nach“ (Variable, ab Werk 30 min) auf Abwesend. Bei Rückkehr sofort zurück.

## Funk und Duty Cycle

Ein neuer Sollwert geht sofort raus. Stimmt die Rückmeldung des Geräts nicht, wird höchstens alle 5 Minuten wiederholt, je Raum höchstens 12-mal pro Stunde, und insgesamt sendet ein Raum höchstens 30-mal pro Stunde. Nach einem Neustart senden die Räume nacheinander. In der Zentrale unter „Funk (Duty Cycle)“ kann die Duty-Cycle-Variable der CCU eingetragen werden; ab der eingestellten Grenze (Standard 80 %) pausieren alle Räume. Den Grund einer Pause zeigt die Variable „Funkpause“ (hängt am Schalter „Störung“).

## Wochenpläne und Feiertage

Unter jedem Raum liegen zwei Wochenplan-Ereignisse: **Wochenplan normal** (Mo–Fr, Sa, So)
und **Wochenplan Feiertag** (ein Tagesprofil). Beide sind in der Visualisierung bearbeitbar.
Die Feiertage berechnet die Zentrale ohne Internet für das gewählte Bundesland, dazu kommen eigene Tage.
Mit **Feiertag wie Sonntag** gilt an Feiertagen der Sonntag des Normalplans.
In den Plänen zählen nur die Aktionen des Moduls (Frostschutz bis Komfort); selbst angelegte weitere Aktionen werden ignoriert.

## Annahmen dieser Version

- Variante A: Das Thermostat regelt das Ventil selbst, Symcon schreibt nur die Solltemperatur.
  Eine eigene PI-Regelung für Schaltaktoren ist nicht enthalten.
- Der 7. Modus ist Frostschutz.
- Der Feiertagsplan ist ein Tagesprofil, kein zweiter vollständiger Wochenplan.
- Feiertage nur für Deutschland. Fronleichnam in Teilen von Sachsen und Thüringen sowie
  Mariä Himmelfahrt in Teilen Bayerns sind nicht enthalten (bei Bedarf als eigener Feiertag eintragen).
- Die Störungsüberwachung der Stellantriebe ist standardmäßig aus, weil manche Systeme nur bei Änderung senden.

## Kachel-Designs (ab 2.0)

Beide Kacheln (Raum und Hausübersicht) gibt es in fünf Designs: 0 Standard, 2 Rundskala, 3 Kompakt, 4 Farbige Karten, 9 Zwei Spalten. (Minimal und Fokus Soll wurden in 2.1 wieder entfernt.) Alle Designs können dasselbe: Soll − und +, Boost, Zurück zu Auto, ⚙ mit Betriebsart und Anzeige-Schaltern, Wochenpläne, Protokoll und Temperaturen je Modus. Hell und dunkel kommen aus der Kachel-Visualisierung.

- **Für alle Räume:** Variablen „Design am PC“ und „Design am Handy“ in der Zentrale (ab Werk beide Standard). Gilt auch für die Hausübersicht. Die Kachel erkennt das Gerät selbst: Handy = Touch-Bedienung und Bildschirm unter 600 Pixel an der kurzen Seite; Tablets zählen als PC.
- **Für einen Raum (ab 2.5 je Gerät):** Variablen „Design am PC“ und „Design am Handy“ im Raum, oder in der Kachel unter ⚙ → „Design der Kachel“. „wie Zentrale“ (ab Werk) übernimmt das jeweilige Design der Zentrale. Beide Variablen werden mit „Einstellungen anzeigen“ ein- und ausgeblendet. Beim Update auf 2.5 werden beide einmalig auf „wie Zentrale“ gesetzt.
- **Fehlersuche:** In der Instanzkonfiguration des Raums „Diagnose in der Kachel anzeigen“ einschalten. Die Kachel zeigt dann unten Gerät, Größe, gültiges Design und die letzten Berührungen.
- Umschalten wirkt sofort, ohne Neuladen.

**Ein Design entfernen:** In `libs/HeizungHelper.php` den Eintrag in `HZHelper::DESIGNS` löschen, in `HeizungRaum/module.html` die Funktion `head…` und ihren Eintrag in `HEADS`, in `HeizungZentrale/module.html` die Funktion `ov…` und ihren Eintrag in `OVERVIEWS`. Danach das Modul neu laden. Räume, die noch auf dem entfernten Design stehen, gehen auf „wie Zentrale“, die Zentrale auf Standard; das Profil wird beim nächsten Laden bereinigt.

## Änderungen

| Version | Änderung |
| --- | --- |
| 4.0 | Warnung „InstanceInterface is not available“ (Raum, Tick) nach einem Modul-Update behoben: Fällt ein Timer eines Raums oder der Zentrale genau in den Moment, in dem Symcon die Instanz neu lädt, wird dieser Durchlauf ausgelassen (der nächste folgt nach spätestens einer Minute). |
| 3.9 | Archiv: eigener Bereich „Verlauf“ im Raum mit drei Haken – Ist-Temperatur, Solltemperatur, Luftfeuchte (ab Werk alle an). Haken weg beendet die Aufzeichnung dieses Werts, die bisherigen Daten bleiben. |
| 3.8 | Fenster vom Thermostat und derselbe Fensterkontakt dürfen gleichzeitig eingetragen sein (Hinweis im Formular angepasst). Geräteüberwachung: Ein Gerät gilt erst als nicht erreichbar, wenn keine seiner Variablen mehr meldet (vorher konnte ein Wert, der nur bei Änderung kommt, wie „Fenster offen“ am Thermostat, eine falsche Störung auslösen). |
| 3.7 | Fehler behoben: Beim Öffnen eines Fensters erschien „Manuell … bis …“. Ursache: Das Homematic-Thermostat senkt bei offenem Fenster selbst ab; diese Änderung kam vor dem Ende der Fenster-Verzögerung an und wurde als Drehen von Hand gewertet. Jetzt gelten Änderungen am Gerät bei offenem Fenster und bis 5 min nach einem Fensterwechsel nicht als Override, ein gerade so entstandener wird verworfen. Neu: Luftfeuchte wird mit archiviert (wenn vorhanden). Schalter „Push-Nachrichten für diesen Raum“ (unter Einstellungen, ab Werk an). Fensterkontakte mit Zahlenwert: Spalte „Art“ (automatisch, Kontakt 0/1, Drehgriff 0/1/2); automatisch erkennt einen Kontakt 0/1 (z. B. HmIP-SWDO) am Profil. Invertiert gilt jetzt auch für Zahlenwerte. |
| 3.6 | Fehlerbehebungen: Ein Raum rechnet nie mehr zweimal gleichzeitig (Minutentakt, Schaltpunkt, Fenster und Zentrale konnten zusammenfallen und dann doppelt funken oder Protokolleinträge verlieren). Push-Nachricht wird ohne Sprungziel erneut gesendet, falls der Raum nicht in der gewählten Visualisierung liegt. |
| 3.5 | Hausübersicht Kompakt: Soll steht vor Ist (breite Tabelle und schmale Handy-Ansicht). |
| 3.4 | Push-Nachrichten ausschaltbar: neuer Schalter „Push-Nachrichten“ in der Zentrale (auch in der App bedienbar, ab Werk an, wirkt nur mit gewählter Visualisierung). Aus = keine Nachrichten, die Testnachricht geht trotzdem. |
| 3.3 | Push-Nachrichten (Zentrale › „Push-Nachrichten“, ab Werk aus): bei Störung (Gerät meldet nicht mehr, und wenn sie behoben ist), Fenster länger offen als eingestellt (30 min) und Funkpause; jede Meldung kommt nur einmal, die ersten 10 min nach einem Start keine; Button „Testnachricht senden“. Ist- und Solltemperatur werden automatisch im Archiv aufgezeichnet (Raum › „Verlauf … aufzeichnen“, ab Werk an). Hausübersicht Kompakt: neue Spalte Ventil nach Luftfeuchte („30 % / 55 %“), schmal in der ersten Zeile. Intern: ein Raum fragt die Zentrale pro Durchlauf nur noch einmal ab (vorher bis zu 5-mal), die Zentrale fragt bei der Meldung eines Raums nicht mehr alle anderen Räume ab. |
| 3.2 | Hausübersicht, Design Kompakt: In der Spalte Status steht beim aktuellen Modus die Temperatur in Klammern, wie bei der nächsten Schaltung, z. B. „Komfort (21,0 °C) 20:00 → Eco (20,0 °C)“ (bei Aus ohne Temperatur). |
| 3.1 | Fehlerbehebungen: Wochenpläne schalten an den Tagen der Zeitumstellung zur richtigen Uhrzeit (bis 3.0 im März eine Stunde zu spät, im Oktober eine zu früh; betraf auch „Nächste Schaltung“ und das Override-Ende). Von Hand im Wochenplan angelegte fremde Aktionen werden ignoriert statt PHP-Fehler auszulösen. Nach „Wochenpläne zurücksetzen“ werden Planänderungen wieder sofort übernommen. „Boost beenden“ holt ein Homematic-Thermostat sofort zurück (bis 3.0 bis zu 5 min Verzögerung). Sommerabschaltung im Formular ausgeschaltet wirkt sofort, nicht erst um Mitternacht. Tagesmittel der Außentemperatur wird nicht mehr gelegentlich doppelt gezählt. Tagesbalken zeigt auch den Abschnitt vor dem ersten Schaltpunkt. Hausübersicht: Abfragen an noch ladende Räume abgefangen, Kompakt-Liste zeichnet am Handy nicht mehr bei jedem Größenwechsel neu (Antippen ging verloren). |
| 3.0 | Hausübersicht immer aktuell: Änderungen an den Wochenplänen werden sofort übernommen (nach 2 s, auch Status und nächste Schaltung im Raum), ein Raum gibt seinen neuen Zustand bei jeder Änderung (Betriebsart, Plan, Boost …) direkt an die Zentrale mit, die Zentrale gleicht die Liste zusätzlich jede Minute ab. |
| 2.9 | Warnung „InstanceInterface is not available“ (Zentrale, ResyncRooms) behoben: Räume, die nach Modul-Update oder Neustart gerade noch laden, werden übersprungen; sie rechnen und senden beim eigenen Start selbst. |
| 2.8 | Temperaturen im Wochenplan: Aktionen heißen „Komfort – 21,0 °C“ usw. (Temperaturen des Raums, passen sich bei Änderung automatisch an, nur Beschriftung, kein Funk). In der Kachel stehen Modus und Temperatur in den Plan-Balken, so weit Platz ist. |
| 2.7 | Hausübersicht, Design Kompakt: Spalten Raum, Ist, Soll, Luftfeuchte, Betriebsart, Status (Modus mit nächstem Schaltpunkt), Fenster, Grund. Auf schmalen Kacheln (Handy) zweizeilig je Raum. |
| 2.6 | Raum-Konfiguration: Feld „Bewegungsmelder (optional)“ mit kurzer Beschriftung und Erklärung darunter (Komfort wird ohne Bewegung zu Eco, nur in Auto). |
| 2.5 | ⚙ am Handy neu gebaut statt weiterer Workarounds: normale Klicks ohne Pointer-Tricks, ⚙ schaltet nur noch ein- und aus (kein Neuzeichnen), Zustand übersteht Aktualisierungen und Neuladen. Am Handy ersetzen die Einstellungen den Kachelinhalt (mit „Fertig“), statt unten außerhalb der sichtbaren Kachel zu erscheinen. Raum-Design je Gerät („Design am PC“/„Design am Handy“). Diagnose-Overlay als Schalter in der Raum-Konfiguration. Hausübersicht ebenfalls ohne Pointer-Tricks. |
| 2.4 | Fehler aus 2.2/2.3 behoben: Am Handy klappte ⚙ sofort wieder zu (ein nachlaufender Klick löste die Taste ein zweites Mal aus). Handy-Erkennung zusätzlich über die Gerätekennung. Debug-Ausgabe im Raum zeigt, welches Design gilt und ob es im Raum fest gewählt ist. |
| 2.3 | Getrennte Designs für PC und Handy: Zentrale-Variablen „Design am PC“ (bisher „Design der Kacheln“) und „Design am Handy“, beide ab Werk Standard. |
| 2.2 | Bedienung am Handy: Tasten lösen schon beim Loslassen des Fingers aus (die Symcon-App verzögert Klicks in Kacheln), während der Finger liegt wird die Kachel nicht neu gezeichnet, und die Module senden nur noch geänderte Kachel-Daten (vorher bei jeder Sensor-Meldung). |
| 2.1 | Designs Minimal und Fokus Soll entfernt (Räume darauf gehen auf „wie Zentrale“, die Zentrale auf Standard). Einstellungen (⚙) öffnen schneller: Sie erscheinen direkt unter dem Kopf der Kachel statt ganz unten unter Plänen und Protokoll, die Kachel springt dorthin, das Antippen reagiert am Handy ohne Verzögerung, und unveränderte Updates zeichnen die Kachel nicht mehr neu. Schaltprotokoll bricht auf schmalen Kacheln sauber um. |
| 2.0 | Umschaltbare Kachel-Designs: Minimal, Rundskala, Kompakt, Farbige Karten, Zwei Spalten und Fokus Soll zusätzlich zu Standard, für Raum-Kachel und Hausübersicht. Auswahl hausweit in der Zentrale („Design der Kacheln“) und je Raum („Design der Kachel“, ab Werk „wie Zentrale“, auch unter ⚙ in der Kachel). Designs sind einzeln entfernbar. |
| 1.9.1 | Beide Kacheln an die Kachel-Visualisierung angepasst: deren Ränder, Schrift und Farben (Akzent, Text, Fehler) werden genutzt, kein eigener Titel mehr (keine Überlagerung mit Titel und Vergrößern-Symbol), Statuszeile wieder einzeilig, nichts mehr abgeschnitten, „1 Raum“. |
| 1.9 | Neue Kachel „Hausübersicht“ der Zentrale (alle Räume mit Ist, Soll, farbigem Status, Fenster, Störung; Kacheln oder Liste; Klick öffnet den Raum). Geräte-Erreichbarkeit: „Störung“ ist jetzt Text, z. B. „STA-Essen-Ost nicht erreichbar seit 14:20“ (Zentrale → Geräte-Erreichbarkeit, ab Werk 120 min, 0 = aus), Beginn und Ende im Schaltprotokoll. Anwesenheit: Variable „Abwesend nach“ in der Zentrale (ab Werk 30 min), Rückkehr sofort. „Nächste Schaltung“ steht direkt unter „Status“, vor den Wochenplänen. |
| 1.8.9 | Wochenpläne hängen wieder allein an „Wochenpläne anzeigen“ (Kopplung an „Einstellungen anzeigen“ aus 1.8.7/1.8.8 zurückgenommen). Schalter „Nächste Schaltungen anzeigen“ heißt jetzt „Nächste Schaltung anzeigen“. |
| 1.8.8 | Wochenpläne: „Einstellungen anzeigen“ schaltet „Wochenpläne anzeigen“ mit um, statt die Pläne fest zu sperren. So lassen sie sich jederzeit wieder einblenden. |
| 1.8.7 | Wochenpläne werden zusätzlich von „Einstellungen anzeigen“ ausgeblendet, im Alltag bleibt „Nächste Schaltung“. Alte Variable „Nächste Schaltungen“ wird umbenannt. „Funkpause“ nur sichtbar, solange eine Pause läuft. |
| 1.8.6 | Schutz des Funkbudgets (Duty Cycle): neuer Sollwert wird sofort gesendet, Wiederholungen ohne neuen Wert höchstens alle 5 Minuten, je Raum höchstens 12 Wiederholungen bzw. 30 Sendungen pro Stunde, Räume senden nach Neustart nacheinander, optional Pause ab einstellbarem Duty Cycle der CCU (Zentrale → Funk). Variable „Funkpause“ zeigt den Grund. |
| 1.8.5 | Das Formular des Raums nennt oben im Klartext, welche eingetragene Variable (Feld, Gerät, Name, ID) ausgetragen werden muss. Statuscode 202 fällt auf „inaktiv“ zurück, falls Symcon das Modul noch nicht neu geladen hat. |
| 1.8.4 | Variablen eines klassischen Homematic-Thermostats (Kanal mit Betriebsmodus) werden als Schreibziel generell abgelehnt (Status 202). Solche Thermostate, auch ein Heizkörperthermostat ohne Wandthermostat, unter „Homematic (klassisch)“ wählen. |
| 1.8.3 | Schutz: Nur lesbare Homematic-Variablen (Betriebsmodus, Boost Status, Ventilöffnung, Ist-Werte …) und Variablen des gewählten Homematic-Geräts werden als Schreibziel abgelehnt (Status 202), Symcon schreibt dort nie hin. |
| 1.8.2 | Luftfeuchte wird auch ohne eigenes Feld gefunden: im Homematic-Thermostat (ACTUAL_HUMIDITY oder HUMIDITY) oder im selben Gerät wie die Ist-Temperatur. |
| 1.8.1 | Fehler beim Anlegen der Zentrale behoben („InstanceInterface is not available“, json_decode-TypeError): Die Räume werden erst kurz nach dem Übernehmen neu gerechnet, und ein Raum fragt die Zentrale nur, wenn sie bereit ist. Alle JSON-Lesestellen abgesichert. |
| 1.8 | Luftfeuchte als eigene Variable und in der Kachel, mit Anzeige-Schalter (Quelle: Homematic automatisch oder Feld „Luftfeuchte“). Ohne Quelle bleibt sie ausgeblendet. |
| 1.7 | Klassisches Homematic direkt: Thermostat-Instanz wählen, Variablen automatisch, Soll per MANU_MODE, Boost per BOOST_MODE mit Restzeit, Fenster vom Thermostat. „Nächste Schaltung“ zeigt nur noch die nächste, mit Uhrzeit. Neues Schaltprotokoll (ab Werk aus). Status in der Kachel farbig je Modus, Fenster offen und Störung hervorgehoben. Ventilposition als „3 % / 20 % / 15 %“ (die Variable ist jetzt Text; eine bisherige Archivierung der Zahl beginnt neu). „Feiertag wie Sonntag“ hängt am Sammelschalter „Einstellungen“. |
| 1.6 | Neuer Anzeige-Schalter „Override aktiv bis“, ab Werk aus. Wird vom Sammelschalter „Einstellungen anzeigen“ mit ausgeblendet. |
| 1.5 | Neue Zeile „Status“ (Modus und Grund zusammen). „Aktiver Modus“ und „Grund“ bleiben für Skripte erhalten, sind aber ausgeblendet. |
| 1.4 | Anzeige-Schalter nur noch im Raum (an/aus), Sammelschalter „Einstellungen anzeigen“ blendet Modus-Temperaturen und alle Anzeige-Schalter aus. Zentrale ohne Anzeige-Variablen (werden beim Update entfernt, Raum-Einstellungen aus 1.3 übernommen: „aus“ bleibt aus). Wiederanlauf-Schutz nach Neustart und Ausfall der Zentrale. |
| 1.3 | Autor auf Zerfasm gesetzt. |
| 1.2 | Neuer Anzeige-Schalter „Temperaturen je Modus“ (Zentrale und Raum). Die Temperaturen stehen bei eingeschaltetem Schalter direkt in der Kachel statt nur unter ⚙. |
| 1.1 | Anzeige-Schalter hausweit in der Zentrale, Raum wählt „wie Zentrale / an / aus“. Die alten Raum-Schalter aus 1.0 werden beim Update automatisch entfernt. Wochenpläne stehen unter „Grund“. |
| 1.0 | Erste Version |

## Funktionen für Skripte

| Funktion | Zweck |
| --- | --- |
| `HZR_Update(int $id)` | Raum neu berechnen |
| `HZR_Resync(int $id)` | Raum neu berechnen und Sollwert fest senden |
| `HZR_ResetSchedules(int $id)` | Beide Wochenpläne auf Standard |
| `HZR_SetModeTemperatures(int $id, string $json)` | Temperaturen setzen, z. B. `{"5":21.5}` |
| `HZR_GetState(int $id)` | Kurzstatus als JSON |
| `HZZ_NotifyRooms(int $id)` | Alle Räume neu berechnen |
| `HZZ_GetHolidayName(int $id, int $timestamp)` | Feiertagsname oder Leerstring |
| `HZZ_ApplyDefaultsToRooms(int $id)` | Standardtemperaturen auf alle Räume |

Hausmodus und Urlaub setzt man per `RequestAction` auf die Variablen der Zentrale.
