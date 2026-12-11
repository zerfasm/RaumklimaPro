<?php

declare(strict_types=1);

/**
 * Raumklima Zentrale
 * Hausweite Vorgaben für alle Raumklima-Pro-Räume:
 * Anwesenheit (einmal zentral), Haus abwesend, Urlaub, Sommerbetrieb,
 * Feiertage, Außentemperatur, Duty Cycle und Meldungen.
 */
class RaumklimaZentrale extends IPSModule
{
    private const STATES = [
        'BW' => 'Baden-Württemberg', 'BY' => 'Bayern', 'BE' => 'Berlin', 'BB' => 'Brandenburg',
        'HB' => 'Bremen', 'HH' => 'Hamburg', 'HE' => 'Hessen', 'MV' => 'Mecklenburg-Vorpommern',
        'NI' => 'Niedersachsen', 'NW' => 'Nordrhein-Westfalen', 'RP' => 'Rheinland-Pfalz',
        'SL' => 'Saarland', 'SN' => 'Sachsen', 'ST' => 'Sachsen-Anhalt', 'SH' => 'Schleswig-Holstein',
        'TH' => 'Thüringen'
    ];

    public function Create()
    {
        parent::Create();

        // Anwesenheit
        $this->RegisterPropertyInteger('PresenceVariable', 0);
        $this->RegisterPropertyBoolean('PresenceInvert', false);
        $this->RegisterPropertyInteger('AwayDelay', 15);

        // Urlaub
        $this->RegisterPropertyInteger('ReturnPreheatHours', 3);

        // Sommerbetrieb
        $this->RegisterPropertyInteger('OutdoorTemperatureVariable', 0);
        $this->RegisterPropertyFloat('SummerThreshold', 18.0);
        $this->RegisterPropertyInteger('SummerHours', 2);

        // Feiertage
        $this->RegisterPropertyString('State', 'BY');
        $this->RegisterPropertyBoolean('AssumptionDay', false);
        $this->RegisterPropertyBoolean('AugsburgPeaceFestival', false);

        // Homematic
        $this->RegisterPropertyInteger('DutyCycleBidCos', 0);
        $this->RegisterPropertyInteger('DutyCycleHmIP', 0);
        $this->RegisterPropertyInteger('DutyCycleLimit', 80);

        // Meldungen
        $this->RegisterPropertyInteger('NotificationVisu', 0);
        $this->RegisterPropertyBoolean('NotificationsEnabled', true);

        $this->RegisterAttributeInteger('AbsentSince', 0);
        $this->RegisterAttributeInteger('WarmSince', 0);
        $this->RegisterAttributeInteger('ColdSince', 0);

        $this->RegisterTimer('AwayTimer', 0, 'RKZ_Evaluate($_IPS[\'TARGET\']);');
        $this->RegisterTimer('EvaluateTimer', 0, 'RKZ_Evaluate($_IPS[\'TARGET\']);');

        $this->RegisterProfiles();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterVariableBoolean('Presence', 'Jemand zu Hause', 'RKZ.Presence', 10);
        $this->RegisterVariableBoolean('HouseAway', 'Haus abwesend', '~Switch', 20);
        $this->EnableAction('HouseAway');
        $this->RegisterVariableBoolean('AwayEffective', 'Abwesend wirksam', 'RKZ.Active', 30);
        $this->RegisterVariableBoolean('Vacation', 'Urlaub', '~Switch', 40);
        $this->EnableAction('Vacation');
        $this->RegisterVariableInteger('VacationStart', 'Urlaub von', '~UnixTimestampDate', 41);
        $this->EnableAction('VacationStart');
        $this->RegisterVariableInteger('VacationEnd', 'Urlaub bis', '~UnixTimestampDate', 42);
        $this->EnableAction('VacationEnd');
        $this->RegisterVariableBoolean('VacationEffective', 'Urlaub wirksam', 'RKZ.Active', 43);
        $this->RegisterVariableBoolean('SummerAuto', 'Sommerbetrieb automatisch', '~Switch', 50);
        $this->EnableAction('SummerAuto');
        $this->RegisterVariableBoolean('SummerEffective', 'Sommerbetrieb wirksam', 'RKZ.Active', 51);
        $this->RegisterVariableBoolean('HolidayToday', 'Heute Feiertag', 'RKZ.Active', 60);
        $this->RegisterVariableFloat('OutdoorTemperature', 'Außentemperatur', '~Temperature', 70);
        $this->RegisterVariableInteger('DutyCycle', 'Duty Cycle', '~Intensity.100', 80);
        $this->RegisterVariableString('Status', 'Status', '', 90);

        // Nachrichten neu registrieren
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }
        foreach (['PresenceVariable', 'OutdoorTemperatureVariable', 'DutyCycleBidCos', 'DutyCycleHmIP'] as $prop) {
            $vid = $this->ReadPropertyInteger($prop);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $this->RegisterMessage($vid, VM_UPDATE);
            }
        }

        if (!array_key_exists($this->ReadPropertyString('State'), self::STATES)) {
            $this->SetStatus(201);
            return;
        }
        $this->SetStatus(102);

        $this->SetTimerInterval('EvaluateTimer', 5 * 60 * 1000);
        $this->Evaluate();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE) {
            $this->Evaluate();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'HouseAway':
            case 'Vacation':
            case 'SummerAuto':
                $this->SetValue($Ident, (bool) $Value);
                break;
            case 'VacationStart':
            case 'VacationEnd':
                $this->SetValue($Ident, (int) $Value);
                break;
            default:
                throw new Exception('Unbekannte Aktion: ' . $Ident);
        }
        $this->Evaluate();
    }

    // ---------------------------------------------------------------
    // Öffentliche Funktionen
    // ---------------------------------------------------------------

    public function Evaluate()
    {
        $now = time();

        // Anwesenheit
        $home = $this->ReadPresence();
        $this->SetValueIfChanged('Presence', $home);
        if ($home) {
            $this->WriteAttributeInteger('AbsentSince', 0);
            $this->SetTimerInterval('AwayTimer', 0);
            $absentLongEnough = false;
        } else {
            $since = $this->ReadAttributeInteger('AbsentSince');
            if ($since === 0) {
                $since = $now;
                $this->WriteAttributeInteger('AbsentSince', $since);
            }
            $delay = max(0, $this->ReadPropertyInteger('AwayDelay')) * 60;
            $absentLongEnough = ($now - $since) >= $delay;
            $rest = $since + $delay - $now;
            $this->SetTimerInterval('AwayTimer', $absentLongEnough ? 0 : max(1, $rest) * 1000);
        }
        $this->SetValueIfChanged('AwayEffective', $this->GetValue('HouseAway') || $absentLongEnough);

        // Urlaub
        $vacation = $this->GetValue('Vacation');
        $start = (int) $this->GetValue('VacationStart');
        $end = (int) $this->GetValue('VacationEnd');
        $vacEffective = false;
        if ($vacation) {
            $endOfDay = $end > 0 ? strtotime('tomorrow', $end) : 0;
            if ($endOfDay > 0 && $now >= $endOfDay) {
                // Urlaub vorbei: Schalter automatisch aus
                $this->SetValue('Vacation', false);
            } else {
                $preheat = max(0, $this->ReadPropertyInteger('ReturnPreheatHours')) * 3600;
                $startOk = $start === 0 || $now >= $start;
                $endOk = $endOfDay === 0 || $now < ($endOfDay - $preheat);
                $vacEffective = $startOk && $endOk;
            }
        }
        $this->SetValueIfChanged('VacationEffective', $vacEffective);

        // Außentemperatur und Sommerbetrieb
        $outVar = $this->ReadPropertyInteger('OutdoorTemperatureVariable');
        $summer = false;
        if ($outVar > 0 && IPS_VariableExists($outVar)) {
            $outside = (float) GetValue($outVar);
            $this->SetValueIfChanged('OutdoorTemperature', $outside);
            $threshold = $this->ReadPropertyFloat('SummerThreshold');
            $hold = max(0, $this->ReadPropertyInteger('SummerHours')) * 3600;
            $wasSummer = (bool) $this->GetValue('SummerEffective');
            if ($outside >= $threshold) {
                $this->WriteAttributeInteger('ColdSince', 0);
                if ($this->ReadAttributeInteger('WarmSince') === 0) {
                    $this->WriteAttributeInteger('WarmSince', $now);
                }
                $summer = $wasSummer || ($now - $this->ReadAttributeInteger('WarmSince')) >= $hold;
            } else {
                $this->WriteAttributeInteger('WarmSince', 0);
                if ($this->ReadAttributeInteger('ColdSince') === 0) {
                    $this->WriteAttributeInteger('ColdSince', $now);
                }
                // 1 K Hysterese und gleiche Haltezeit zum Ausschalten
                $summer = $wasSummer && ($outside >= $threshold - 1.0 || ($now - $this->ReadAttributeInteger('ColdSince')) < $hold);
            }
        }
        $this->SetValueIfChanged('SummerEffective', $this->GetValue('SummerAuto') && $summer);

        // Feiertag
        $this->SetValueIfChanged('HolidayToday', $this->IsHoliday($now));

        // Duty Cycle
        $this->SetValueIfChanged('DutyCycle', $this->GetDutyCycle());

        $this->SetValueIfChanged('Status', $this->BuildStatus());
    }

    public function SetHouseAway(bool $Active)
    {
        $this->SetValue('HouseAway', $Active);
        $this->Evaluate();
    }

    public function SetVacation(int $Start, int $End)
    {
        if ($End > 0 && $Start > 0 && $End < $Start) {
            throw new Exception('Urlaubsende liegt vor dem Beginn');
        }
        $this->SetValue('VacationStart', $Start);
        $this->SetValue('VacationEnd', $End);
        $this->SetValue('Vacation', true);
        $this->Evaluate();
    }

    public function CancelVacation()
    {
        $this->SetValue('Vacation', false);
        $this->Evaluate();
    }

    public function IsHoliday(int $Timestamp): bool
    {
        $date = date('Y-m-d', $Timestamp);
        return in_array($date, $this->GetHolidays((int) date('Y', $Timestamp)), true);
    }

    public function GetDutyCycle(): int
    {
        $max = 0;
        foreach (['DutyCycleBidCos', 'DutyCycleHmIP'] as $prop) {
            $vid = $this->ReadPropertyInteger($prop);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $max = max($max, (int) round((float) GetValue($vid)));
            }
        }
        return $max;
    }

    public function DutyCycleTooHigh(): bool
    {
        return $this->GetDutyCycle() >= $this->ReadPropertyInteger('DutyCycleLimit');
    }

    public function Notify(string $Title, string $Text)
    {
        if (!$this->ReadPropertyBoolean('NotificationsEnabled')) {
            return;
        }
        $this->LogMessage($Title . ': ' . $Text, KL_NOTIFY);
        $visu = $this->ReadPropertyInteger('NotificationVisu');
        if ($visu > 0 && IPS_InstanceExists($visu)) {
            if (function_exists('VISU_PostNotification')) {
                @VISU_PostNotification($visu, $Title, $Text, 'Radiator', 0);
            } elseif (function_exists('WFC_PushNotification')) {
                @WFC_PushNotification($visu, $Title, $Text, '', 0);
            }
        }
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $options = [];
        foreach (self::STATES as $code => $name) {
            $options[] = ['caption' => $name, 'value' => $code];
        }
        foreach ($form['elements'] as &$panel) {
            if (($panel['caption'] ?? '') === 'Feiertage') {
                foreach ($panel['items'] as &$item) {
                    if (($item['name'] ?? '') === 'State') {
                        $item['options'] = $options;
                    }
                }
            }
        }
        return json_encode($form);
    }

    // ---------------------------------------------------------------
    // Intern
    // ---------------------------------------------------------------

    private function ReadPresence(): bool
    {
        $vid = $this->ReadPropertyInteger('PresenceVariable');
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return true; // ohne Variable: immer zu Hause
        }
        $home = (bool) GetValue($vid);
        return $this->ReadPropertyBoolean('PresenceInvert') ? !$home : $home;
    }

    private function GetHolidays(int $year): array
    {
        $state = $this->ReadPropertyString('State');
        $easter = $this->EasterSunday($year);
        $d = static function (int $offset) use ($easter): string {
            return date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days', $easter));
        };
        $list = [
            "$year-01-01", $d(-2), $d(1), "$year-05-01", $d(39), $d(50),
            "$year-10-03", "$year-12-25", "$year-12-26"
        ];
        if (in_array($state, ['BW', 'BY', 'ST'], true)) {
            $list[] = "$year-01-06";
        }
        if (in_array($state, ['BE', 'MV'], true)) {
            $list[] = "$year-03-08";
        }
        if ($state === 'TH') {
            $list[] = "$year-09-20";
        }
        if (in_array($state, ['BW', 'BY', 'HE', 'NW', 'RP', 'SL'], true)) {
            $list[] = $d(60); // Fronleichnam
        }
        if ($state === 'SL' || ($state === 'BY' && $this->ReadPropertyBoolean('AssumptionDay'))) {
            $list[] = "$year-08-15";
        }
        if ($state === 'BY' && $this->ReadPropertyBoolean('AugsburgPeaceFestival')) {
            $list[] = "$year-08-08";
        }
        if (in_array($state, ['BB', 'HB', 'HH', 'MV', 'NI', 'SN', 'ST', 'SH', 'TH'], true)) {
            $list[] = "$year-10-31";
        }
        if (in_array($state, ['BW', 'BY', 'NW', 'RP', 'SL'], true)) {
            $list[] = "$year-11-01";
        }
        if ($state === 'SN') {
            // Buß- und Bettag: Mittwoch vor dem 23. November
            $list[] = date('Y-m-d', strtotime('last wednesday', mktime(0, 0, 0, 11, 23, $year)));
        }
        return $list;
    }

    private function EasterSunday(int $year): int
    {
        // Gaußsche Osterformel (Anonymer gregorianischer Algorithmus)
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
        return mktime(0, 0, 0, $month, $day, $year);
    }

    private function BuildStatus(): string
    {
        $parts = [];
        $parts[] = $this->GetValue('AwayEffective') ? 'Abwesend' : 'Jemand zu Hause';
        if ($this->GetValue('VacationEffective')) {
            $parts[] = 'Urlaub bis ' . date('d.m.', (int) $this->GetValue('VacationEnd'));
        }
        if ($this->GetValue('SummerEffective')) {
            $parts[] = 'Sommerbetrieb';
        }
        if ($this->GetValue('HolidayToday')) {
            $parts[] = 'Feiertag';
        }
        $dc = (int) $this->GetValue('DutyCycle');
        if ($dc > 0) {
            $parts[] = 'Duty Cycle ' . $dc . ' %';
        }
        return implode(' · ', $parts);
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function RegisterProfiles(): void
    {
        if (!IPS_VariableProfileExists('RKZ.Presence')) {
            IPS_CreateVariableProfile('RKZ.Presence', VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileIcon('RKZ.Presence', 'Motion');
            IPS_SetVariableProfileAssociation('RKZ.Presence', false, 'Niemand da', '', 0x7C66DC);
            IPS_SetVariableProfileAssociation('RKZ.Presence', true, 'Zu Hause', '', 0x12A594);
        }
        if (!IPS_VariableProfileExists('RKZ.Active')) {
            IPS_CreateVariableProfile('RKZ.Active', VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileAssociation('RKZ.Active', false, 'Nein', '', -1);
            IPS_SetVariableProfileAssociation('RKZ.Active', true, 'Ja', '', 0x1F6FEB);
        }
    }
}
