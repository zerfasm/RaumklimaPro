<?php

declare(strict_types=1);

if (!class_exists('HZHelper')) {
    /**
     * Gemeinsame Konstanten und Hilfsfunktionen für Zentrale und Raum.
     */
    class HZHelper
    {
        // Heizmodi (Profil HZ.Heizmodus)
        public const MODE_AUS = 0;
        public const MODE_FROST = 1;
        public const MODE_ABWESEND = 2;
        public const MODE_ECO = 3;
        public const MODE_NACHT = 4;
        public const MODE_KOMFORT = 5;
        public const MODE_BOOST = 6;

        // Betriebsart des Raums (Profil HZ.Betriebsart): 0 = Auto, sonst Modus + 1
        public const OP_AUTO = 0;

        // Hausmodus (Profil HZ.Hausmodus)
        public const HOUSE_AUTO = 0;
        public const HOUSE_ABWESEND = 1;
        public const HOUSE_URLAUB = 2;
        public const HOUSE_AUS = 3;

        public const MODE_NAMES = [
            0 => 'Aus',
            1 => 'Frostschutz',
            2 => 'Abwesend',
            3 => 'Eco',
            4 => 'Nacht',
            5 => 'Komfort',
            6 => 'Boost',
        ];

        public const MODE_COLORS = [
            0 => 0x8B9099,
            1 => 0x7CC4F5,
            2 => 0xB9A6F0,
            3 => 0x5CC98A,
            4 => 0x8A9BFF,
            5 => 0xF5A142,
            6 => 0xFF7A6A,
        ];

        // Ident der Temperaturvariable je Modus
        public const TEMP_IDENTS = [
            1 => 'Temp_Frost',
            2 => 'Temp_Abwesend',
            3 => 'Temp_Eco',
            4 => 'Temp_Nacht',
            5 => 'Temp_Komfort',
        ];

        public const DEFAULT_TEMPS = [
            1 => 7.0,
            2 => 16.0,
            3 => 18.0,
            4 => 17.0,
            5 => 21.0,
        ];

        // Anzeige-Schalter im Raum: Schlüssel => Bezeichnung (Variable "Anzeige_<Schlüssel>")
        public const SHOW_ITEMS = [
            'Ist'      => 'Ist-Temperatur',
            'Feuchte'  => 'Luftfeuchte',
            'Soll'     => 'Solltemperatur',
            'Ventil'   => 'Ventilposition',
            'Fenster'  => 'Fensterstatus',
            'Plaene'   => 'Wochenpläne',
            'Next'     => 'Nächste Schaltung',
            'Override' => 'Override aktiv bis', // ab Werk aus, steht schon im Status
            'Stoerung' => 'Störung',
            'Protokoll' => 'Schaltprotokoll', // ab Werk aus
            'Temps'    => 'Einstellungen', // Sammelschalter: Modus-Temperaturen und alle anderen Anzeige-Schalter
        ];

        /**
         * Kachel-Designs (Raumkachel und Hausübersicht). Ein Design entfernen: Eintrag hier löschen
         * und die Funktion mit derselben Nummer in HeizungRaum/module.html und HeizungZentrale/module.html.
         */
        public const DESIGNS = [
            0  => 'Standard',
            1  => 'Minimal',
            2  => 'Rundskala',
            3  => 'Kompakt',
            4  => 'Farbige Karten',
            9  => 'Zwei Spalten',
            10 => 'Fokus Soll',
        ];

        public const STATES = [
            ''   => 'Nur bundesweite Feiertage',
            'BW' => 'Baden-Württemberg',
            'BY' => 'Bayern',
            'BE' => 'Berlin',
            'BB' => 'Brandenburg',
            'HB' => 'Bremen',
            'HH' => 'Hamburg',
            'HE' => 'Hessen',
            'MV' => 'Mecklenburg-Vorpommern',
            'NI' => 'Niedersachsen',
            'NW' => 'Nordrhein-Westfalen',
            'RP' => 'Rheinland-Pfalz',
            'SL' => 'Saarland',
            'SN' => 'Sachsen',
            'ST' => 'Sachsen-Anhalt',
            'SH' => 'Schleswig-Holstein',
            'TH' => 'Thüringen',
        ];

        public static function RegisterProfiles(): void
        {
            if (!IPS_VariableProfileExists('HZ.Heizmodus')) {
                IPS_CreateVariableProfile('HZ.Heizmodus', 1);
                IPS_SetVariableProfileIcon('HZ.Heizmodus', 'Temperature');
                foreach (self::MODE_NAMES as $value => $name) {
                    IPS_SetVariableProfileAssociation('HZ.Heizmodus', $value, $name, '', self::MODE_COLORS[$value]);
                }
            }
            if (!IPS_VariableProfileExists('HZ.Betriebsart')) {
                IPS_CreateVariableProfile('HZ.Betriebsart', 1);
                IPS_SetVariableProfileIcon('HZ.Betriebsart', 'Gear');
                IPS_SetVariableProfileAssociation('HZ.Betriebsart', 0, 'Auto', '', 0x4C9EFF);
                for ($m = self::MODE_AUS; $m <= self::MODE_KOMFORT; $m++) {
                    IPS_SetVariableProfileAssociation('HZ.Betriebsart', $m + 1, self::MODE_NAMES[$m], '', self::MODE_COLORS[$m]);
                }
            }
            if (!IPS_VariableProfileExists('HZ.Temperatur')) {
                IPS_CreateVariableProfile('HZ.Temperatur', 2);
                IPS_SetVariableProfileIcon('HZ.Temperatur', 'Temperature');
                IPS_SetVariableProfileValues('HZ.Temperatur', 5, 30, 0.5);
                IPS_SetVariableProfileDigits('HZ.Temperatur', 1);
                IPS_SetVariableProfileText('HZ.Temperatur', '', ' °C');
            }
            if (!IPS_VariableProfileExists('HZ.Ventil')) {
                IPS_CreateVariableProfile('HZ.Ventil', 1);
                IPS_SetVariableProfileIcon('HZ.Ventil', 'Intensity');
                IPS_SetVariableProfileValues('HZ.Ventil', 0, 100, 1);
                IPS_SetVariableProfileText('HZ.Ventil', '', ' %');
            }
            if (IPS_VariableProfileExists('HZ.Anzeige')) {
                // Profil aus Version 1.1 bis 1.3, wird nicht mehr gebraucht
                @IPS_DeleteVariableProfile('HZ.Anzeige');
            }
            self::DesignProfile('HZ.Design', false);
            self::DesignProfile('HZ.DesignRaum', true);
            if (!IPS_VariableProfileExists('HZ.Minuten')) {
                IPS_CreateVariableProfile('HZ.Minuten', 1);
                IPS_SetVariableProfileIcon('HZ.Minuten', 'Clock');
                IPS_SetVariableProfileValues('HZ.Minuten', 0, 240, 5);
                IPS_SetVariableProfileText('HZ.Minuten', '', ' min');
            }
            if (!IPS_VariableProfileExists('HZ.Hausmodus')) {
                IPS_CreateVariableProfile('HZ.Hausmodus', 1);
                IPS_SetVariableProfileIcon('HZ.Hausmodus', 'Home');
                IPS_SetVariableProfileAssociation('HZ.Hausmodus', self::HOUSE_AUTO, 'Auto', '', 0x4C9EFF);
                IPS_SetVariableProfileAssociation('HZ.Hausmodus', self::HOUSE_ABWESEND, 'Abwesend', '', self::MODE_COLORS[2]);
                IPS_SetVariableProfileAssociation('HZ.Hausmodus', self::HOUSE_URLAUB, 'Urlaub', '', self::MODE_COLORS[1]);
                IPS_SetVariableProfileAssociation('HZ.Hausmodus', self::HOUSE_AUS, 'Aus (Sommer)', '', self::MODE_COLORS[0]);
            }
        }

        /** Ostersonntag (Gauß/Meeus, gregorianisch), unabhängig von der Calendar-Erweiterung. */
        /** Profil der Design-Auswahl, Einträge immer passend zu DESIGNS (auch nach dem Entfernen eines Designs). */
        private static function DesignProfile(string $name, bool $withCentral): void
        {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 1);
                IPS_SetVariableProfileIcon($name, 'Paintbrush');
            }
            $wanted = $withCentral ? [-1 => 'wie Zentrale'] + self::DESIGNS : self::DESIGNS;
            $profile = IPS_GetVariableProfile($name);
            foreach ($profile['Associations'] ?? [] as $a) {
                if (!array_key_exists((int) $a['Value'], $wanted)) {
                    IPS_SetVariableProfileAssociation($name, $a['Value'], '', '', -1);
                }
            }
            foreach ($wanted as $value => $label) {
                IPS_SetVariableProfileAssociation($name, $value, $label, '', -1);
            }
        }

        public static function EasterSunday(int $year): int
        {
            $a = $year % 19;
            $b = intdiv($year, 100);
            $c = $year % 100;
            $d = intdiv($b, 4);
            $e = $b % 4;
            $f = intdiv($b + 8, 25);
            $g = intdiv($b - $f + 1, 3);
            $h = (19 * $a + $b - $d - $g + 15) % 30;
            $i = intdiv($c, 4);
            $k = $c % 4;
            $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
            $m = intdiv($a + 11 * $h + 22 * $l, 451);
            $month = intdiv($h + $l - 7 * $m + 114, 31);
            $day = (($h + $l - 7 * $m + 114) % 31) + 1;
            return mktime(12, 0, 0, $month, $day, $year);
        }

        /**
         * Feiertage eines Jahres als ['Y-m-d' => Name].
         * $extra: Liste aus ['Date' => 'TT.MM.' oder 'TT.MM.JJJJ', 'Name' => '...'].
         */
        public static function Holidays(int $year, string $state, array $extra = []): array
        {
            $easter = self::EasterSunday($year);
            $e = function (int $offset) use ($easter): string {
                return date('Y-m-d', strtotime(sprintf('%+d days', $offset), $easter));
            };
            $fix = function (int $month, int $day) use ($year): string {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            };
            $in = function (array $states) use ($state): bool {
                return in_array($state, $states, true);
            };

            $list = [
                $fix(1, 1)   => 'Neujahr',
                $e(-2)       => 'Karfreitag',
                $e(1)        => 'Ostermontag',
                $fix(5, 1)   => 'Tag der Arbeit',
                $e(39)       => 'Christi Himmelfahrt',
                $e(50)       => 'Pfingstmontag',
                $fix(10, 3)  => 'Tag der Deutschen Einheit',
                $fix(12, 25) => '1. Weihnachtstag',
                $fix(12, 26) => '2. Weihnachtstag',
            ];
            if ($in(['BW', 'BY', 'ST'])) {
                $list[$fix(1, 6)] = 'Heilige Drei Könige';
            }
            if ($in(['BE']) || ($in(['MV']) && $year >= 2023)) {
                $list[$fix(3, 8)] = 'Internationaler Frauentag';
            }
            if ($in(['BB'])) {
                $list[$e(0)] = 'Ostersonntag';
                $list[$e(49)] = 'Pfingstsonntag';
            }
            if ($in(['BW', 'BY', 'HE', 'NW', 'RP', 'SL'])) {
                $list[$e(60)] = 'Fronleichnam';
            }
            if ($in(['SL'])) {
                $list[$fix(8, 15)] = 'Mariä Himmelfahrt';
            }
            if ($in(['TH']) && $year >= 2019) {
                $list[$fix(9, 20)] = 'Weltkindertag';
            }
            if ($in(['BB', 'HB', 'HH', 'MV', 'NI', 'SN', 'ST', 'SH', 'TH'])) {
                $list[$fix(10, 31)] = 'Reformationstag';
            }
            if ($in(['BW', 'BY', 'NW', 'RP', 'SL'])) {
                $list[$fix(11, 1)] = 'Allerheiligen';
            }
            if ($in(['SN'])) {
                // Mittwoch vor dem 23. November
                $ts = mktime(12, 0, 0, 11, 22, $year);
                while ((int) date('N', $ts) !== 3) {
                    $ts -= 86400;
                }
                $list[date('Y-m-d', $ts)] = 'Buß- und Bettag';
            }

            foreach ($extra as $row) {
                $date = trim((string) ($row['Date'] ?? ''));
                $name = trim((string) ($row['Name'] ?? '')) ?: 'Eigener Feiertag';
                if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})?$/', $date, $m)) {
                    $y = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : $year;
                    if ($y === $year && checkdate((int) $m[2], (int) $m[1], $y)) {
                        $list[sprintf('%04d-%02d-%02d', $y, (int) $m[2], (int) $m[1])] = $name;
                    }
                }
            }
            ksort($list);
            return $list;
        }

        public static function FormatTemp(float $value): string
        {
            return number_format($value, 1, ',', '') . ' °C';
        }
    }
}
