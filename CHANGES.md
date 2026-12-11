# Änderungen gegenüber Advanced Heating Control 1.3.0

Dies ist eine veränderte Fassung von „Advanced Heating Control“ (Copyright (c) 2026 mwlf01,
https://github.com/mwlf01/IPSymcon-AdvancedHeatingControl), lizenziert unter der EUPL-1.2.
Alle Original-Variablen, Farben, das Konfigurationsformular und das Verhalten sind unverändert.
Modul-ID und Präfix (AHC) sind gleich geblieben, damit vorhandene Instanzen weiterlaufen.

Ergänzt (Dezember 2026):

- Ventilposition je Thermostat (Homematic VALVE_STATE, Homematic IP LEVEL), automatisch erkannt oder
  frei wählbar, plus „Ventilposition Ø“ bei mehreren Stellantrieben; Funktion AHC_GetValvePosition.
- Schalter „Fensterüberwachung aktiv“: aus = Fensterkontakte werden ignoriert und „Fenster offen“
  sowie „Fenster-offen-Temperatur“ ausgeblendet.
- Fensterkontakte auch als Ganzzahl (Homematic / Homematic IP STATE, gekippt = offen),
  Verzögerung für Öffnen und Schließen.
- Neues Modul „Erweiterte Heizungssteuerung Zentrale“ (Präfix AHCC): Anwesenheitsvariable einmal
  zentral, Abwesenheitsverzögerung; schaltet in allen Räumen „Abwesenheitsmodus aktiv“ automatisch
  ein und wieder aus. Pro Raum abschaltbar. Manuelles Umschalten hat Vorrang.
- Boost-Dauer: Boost endet nach x Minuten und springt in den vorherigen Modus zurück.
- Variable „Aktiv wegen“: zeigt, warum gerade welche Temperatur gilt.
- Variable „Gerätestatus“: Batterie schwach / nicht erreichbar der Homematic-Geräte.
- Option: Homematic- und Homematic-IP-Thermostate vor dem Schreiben in den manuellen Modus schalten.
