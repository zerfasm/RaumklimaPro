<?php

declare(strict_types=1);

/**
 * Raumklima Pro – Einzelraum-Heizungssteuerung für Homematic und Homematic IP
 * (RaspberryMatic / CCU) mit Kachel für die Tile-Visualisierung.
 */
class RaumklimaPro extends IPSModule
{
    private const HM_DEVICE_GUID = '{EE4A81C6-5C90-4DB7-AD2F-F6BBD521412E}';
    private const ZENTRALE_GUID = '{A3C0656B-272A-42DE-8824-46DE7869DC69}';

    private const MODE_OFF = 0;
    private const MODE_COMFORT = 1;
    private const MODE_ECO = 2;
    private const MODE_AWAY = 3;
    private const MODE_BOOST = 4;

    private const MODE_NAMES = ['Aus', 'Komfort', 'Eco', 'Abwesend', 'Boost'];
    private const MODE_COLORS = [0x6B7280, 0xE5484D, 0x12A594, 0x7C66DC, 0xEAB308];
    private const MODE_TEMP_IDENT = [null, 'ComfortTemp', 'EcoTemp', 'AwayTemp', 'BoostTemp'];

    private const TEMP_VARS = [
        // Ident => [Name, Standard, Position]
        'ComfortTemp'    => ['Komforttemperatur', 21.0, 30],
        'EcoTemp'        => ['Eco-Temperatur', 18.5, 31],
        'AwayTemp'       => ['Abwesend-Temperatur', 17.0, 32],
        'BoostTemp'      => ['Boost-Temperatur', 24.0, 33],
        'NightTemp'      => ['Nachtabsenkung-Temperatur', 18.0, 34],
        'WindowOpenTemp' => ['Fenster-offen-Temperatur', 12.0, 35],
        'WindowTiltTemp' => ['Fenster-gekippt-Temperatur', 15.0, 36],
        'VacationTemp'   => ['Urlaubstemperatur', 15.0, 37],
        'FrostTemp'      => ['Frostschutz-Temperatur', 7.0, 38]
    ];

    private const TEMP_SHORT = [
        'ComfortTemp' => 'Komfort', 'EcoTemp' => 'Eco', 'AwayTemp' => 'Abwesend', 'BoostTemp' => 'Boost',
        'NightTemp' => 'Nachtabsenkung', 'WindowOpenTemp' => 'Fenster offen', 'WindowTiltTemp' => 'Fenster gekippt',
        'VacationTemp' => 'Urlaub', 'FrostTemp' => 'Frostschutz'
    ];

    private const SWITCH_VARS = [
        'WindowMonitoring'   => ['Fensterüberwachung aktiv', true, 40],
        'NightSetbackActive' => ['Nachtabsenkung aktiv', false, 41],
        'AwayModeActive'     => ['Abwesenheitsmodus aktiv', false, 42],
        'ManualLocked'       => ['Manuelle Bedienung gesperrt', false, 43],
        'PreheatEnabled'     => ['Vorheizen aktiv', true, 44]
    ];

    // ---------------------------------------------------------------
    // Lebenszyklus
    // ---------------------------------------------------------------

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('ZentraleID', 0);
        $this->RegisterPropertyString('Devices', '[]');
        $this->RegisterPropertyString('TemperatureSensors', '[]');
        $this->RegisterPropertyString('WindowContacts', '[]');
        $this->RegisterPropertyInteger('VentilationVariable', 0);
        $this->RegisterPropertyString('Plans', '[{"Name":"Standard","Type":"normal"}]');

        $this->RegisterPropertyString('SendTo', 'all');
        $this->RegisterPropertyBoolean('ForceManualMode', true);
        $this->RegisterPropertyInteger('SendInterval', 20);

        $this->RegisterPropertyFloat('MinTemperature', 5.0);
        $this->RegisterPropertyFloat('MaxTemperature', 30.0);
        $this->RegisterPropertyFloat('TemperatureStep', 0.5);
        $this->RegisterPropertyFloat('OffTemperature', 4.5);
        $this->RegisterPropertyString('RoomTemperatureMode', 'leading');

        $this->RegisterPropertyInteger('WindowOpenDelay', 30);
        $this->RegisterPropertyInteger('WindowCloseDelay', 10);
        $this->RegisterPropertyInteger('WindowReminder', 15);

        $this->RegisterPropertyString('NightFrom', '22:30');
        $this->RegisterPropertyString('NightTo', '05:30');

        $this->RegisterPropertyString('OverrideMode', 'nextswitch');
        $this->RegisterPropertyInteger('OverrideMinutes', 120);
        $this->RegisterPropertyInteger('PreheatMaxHours', 3);

        $this->RegisterPropertyBoolean('NotifyDevices', true);
        $this->RegisterPropertyInteger('NotifyTargetHours', 3);

        $this->RegisterAttributeString('Override', '');
        $this->RegisterAttributeInteger('BoostUntil', 0);
        $this->RegisterAttributeString('LastSent', '{}');
        $this->RegisterAttributeInteger('WindowStable', 0);
        $this->RegisterAttributeInteger('WindowSince', 0);
        $this->RegisterAttributeBoolean('WindowNotified', false);
        $this->RegisterAttributeFloat('HeatRate', 1.0);
        $this->RegisterAttributeString('HeatRun', '');
        $this->RegisterAttributeFloat('LastTarget', 0.0);
        $this->RegisterAttributeInteger('TargetSince', 0);
        $this->RegisterAttributeBoolean('TargetNotified', false);
        $this->RegisterAttributeString('DeviceNotified', '{}');
        $this->RegisterAttributeString('DeviceMap', '[]');

        $this->RegisterTimer('EvaluateTimer', 0, 'RKP_Evaluate($_IPS[\'TARGET\']);');
        $this->RegisterTimer('SendTimer', 0, 'RKP_FlushPending($_IPS[\'TARGET\']);');
        $this->RegisterTimer('WindowTimer', 0, 'RKP_WindowSettled($_IPS[\'TARGET\']);');

        $this->RegisterProfiles();

        // Kachel (HTML-SDK, ab Symcon 7.1)
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterStatusVariables();

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        $min = $this->ReadPropertyFloat('MinTemperature');
        $max = $this->ReadPropertyFloat('MaxTemperature');
        if ($min >= $max) {
            $this->SetStatus(201);
            return;
        }

        // Geräte auflösen und Valve-Variablen pflegen
        $map = [];
        $valveIdents = [];
        foreach (json_decode($this->ReadPropertyString('Devices'), true) ?: [] as $index => $row) {
            $device = $this->ResolveDevice((int) ($row['ObjectID'] ?? 0));
            if ($device === null) {
                continue;
            }
            $device['key'] = 'D' . $index;
            $device['name'] = trim((string) ($row['Name'] ?? '')) !== '' ? (string) $row['Name'] : IPS_GetName($device['inst'] ?: $device['setVar']);
            $device['leading'] = (bool) ($row['Leading'] ?? false);
            $map[] = $device;

            if ($device['valveVar'] > 0) {
                $ident = 'Valve_' . $index;
                $valveIdents[] = $ident;
                $this->RegisterVariableInteger($ident, 'Ventil ' . $device['name'], '~Intensity.100', 60 + $index);
            }
            foreach (['setVar', 'actVar', 'humVar', 'valveVar', 'lowbatVar', 'unreachVar'] as $field) {
                if ($device[$field] > 0) {
                    $this->RegisterMessage($device[$field], VM_UPDATE);
                }
            }
        }
        // verwaiste Ventil-Variablen entfernen
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $obj = IPS_GetObject($child);
            if (strpos($obj['ObjectIdent'], 'Valve_') === 0 && !in_array($obj['ObjectIdent'], $valveIdents, true)) {
                $this->UnregisterVariable($obj['ObjectIdent']);
            }
        }
        $this->WriteAttributeString('DeviceMap', json_encode($map));

        foreach (json_decode($this->ReadPropertyString('TemperatureSensors'), true) ?: [] as $row) {
            $vid = (int) ($row['VariableID'] ?? 0);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $this->RegisterMessage($vid, VM_UPDATE);
            }
        }
        foreach ($this->GetWindowVariables() as $contact) {
            $this->RegisterMessage($contact['var'], VM_UPDATE);
        }
        $vent = $this->ReadPropertyInteger('VentilationVariable');
        if ($vent > 0 && IPS_VariableExists($vent)) {
            $this->RegisterMessage($vent, VM_UPDATE);
        }

        $zid = $this->GetZentrale();
        if ($zid > 0) {
            foreach (['AwayEffective', 'VacationEffective', 'SummerEffective', 'HolidayToday', 'VacationEnd'] as $ident) {
                $vid = @IPS_GetObjectIDByIdent($ident, $zid);
                if ($vid) {
                    $this->RegisterMessage($vid, VM_UPDATE);
                }
            }
        }

        $this->SyncPlans();

        $this->SetStatus(count($map) === 0 ? 202 : 102);
        $this->SetTimerInterval('EvaluateTimer', 60 * 1000);

        $this->UpdateWindowRaw();
        $this->UpdateMeasurements();
        $this->Evaluate();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message !== VM_UPDATE) {
            return;
        }
        // Handänderung am Thermostat?
        foreach ($this->GetDevices() as $device) {
            if ($device['setVar'] === $SenderID) {
                $this->HandleDeviceSetpoint($device, (float) $Data[0]);
                return;
            }
        }
        foreach ($this->GetWindowVariables() as $contact) {
            if ($contact['var'] === $SenderID) {
                $this->UpdateWindowRaw();
                return;
            }
        }
        if ($SenderID === $this->ReadPropertyInteger('VentilationVariable')) {
            $this->Evaluate();
            return;
        }
        $this->UpdateMeasurements();
        $zid = $this->GetZentrale();
        if ($zid > 0 && IPS_GetParent($SenderID) === $zid) {
            $this->Evaluate();
            return;
        }
        $this->PushTile();
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Mode':
                $this->SetMode((int) $Value);
                return;
            case 'TargetTemperature':
                $this->SetTargetTemperature((float) $Value);
                return;
            case 'TargetStep':
                $this->SetTargetTemperature((float) $this->GetValue('TargetTemperature') + (float) $Value);
                return;
            case 'TempStep':
                // Kachel: {"ident":"EcoTemp","delta":0.5}
                $data = json_decode((string) $Value, true);
                $ident = (string) ($data['ident'] ?? '');
                if (array_key_exists($ident, self::TEMP_VARS)) {
                    $this->SetTempVar($ident, (float) $this->GetValue($ident) + (float) ($data['delta'] ?? 0));
                }
                return;
            case 'Boost':
                $this->StartBoost((int) $this->GetValue('BoostDuration'));
                return;
            case 'BackToPlan':
                $this->BackToSchedule();
                return;
            case 'BoostDuration':
                $this->SetValue('BoostDuration', max(15, min(240, (int) $Value)));
                $this->PushTile();
                return;
        }
        if (array_key_exists($Ident, self::TEMP_VARS)) {
            $this->SetTempVar($Ident, (float) $Value);
            return;
        }
        if (array_key_exists($Ident, self::SWITCH_VARS)) {
            $this->SetValue($Ident, (bool) $Value);
            if ($Ident === 'ManualLocked' && $Value) {
                $this->ClearOverride();
            }
            $this->Evaluate();
            return;
        }
        throw new Exception('Unbekannte Aktion: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        // Gefundene Geräte zur Kontrolle anzeigen
        $rows = [];
        foreach ($this->GetDevices() as $d) {
            $rows[] = [
                'Name'   => $d['name'],
                'Type'   => $d['kindLabel'],
                'Role'   => $d['leading'] ? 'führend' : ($d['valveVar'] > 0 ? 'Stellantrieb' : 'Thermostat'),
                'Valve'  => $d['valveVar'] > 0 ? $this->ReadValve($d) . ' %' : '–',
                'Status' => $this->DeviceStatusText($d)
            ];
        }
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'DetectedDevices') {
                $action['values'] = $rows;
            }
        }
        return json_encode($form);
    }

    public function GetVisualizationTile()
    {
        $initial = '<script>handleMessage(' . json_encode(json_encode($this->BuildTileState())) . ');</script>';
        return file_get_contents(__DIR__ . '/module.html') . $initial;
    }

    // ---------------------------------------------------------------
    // Öffentliche Funktionen (RKP_*)
    // ---------------------------------------------------------------

    public function SetMode(int $Mode)
    {
        if ($Mode < self::MODE_OFF || $Mode > self::MODE_BOOST) {
            throw new Exception('Ungültiger Modus');
        }
        if ($Mode === self::MODE_BOOST) {
            $this->StartBoost((int) $this->GetValue('BoostDuration'));
            return;
        }
        $this->WriteAttributeInteger('BoostUntil', 0);
        $this->SetOverride(['kind' => 'mode', 'mode' => $Mode]);
        $this->Evaluate();
    }

    public function SetTargetTemperature(float $Temperature)
    {
        $t = $this->Clamp($this->RoundStep($Temperature));
        $this->WriteAttributeInteger('BoostUntil', 0);
        $this->SetOverride(['kind' => 'temp', 'temp' => $t]);
        $this->Evaluate();
    }

    public function StartBoost(int $Minutes)
    {
        $Minutes = max(5, min(240, $Minutes));
        $this->WriteAttributeInteger('BoostUntil', time() + $Minutes * 60);
        $this->Evaluate();
    }

    public function BackToSchedule()
    {
        $this->WriteAttributeInteger('BoostUntil', 0);
        $this->ClearOverride();
        $this->Evaluate();
    }

    public function SetWindowMonitoring(bool $Active)
    {
        $this->SetValue('WindowMonitoring', $Active);
        $this->Evaluate();
    }

    public function SetAway(bool $Active)
    {
        $this->SetValue('AwayModeActive', $Active);
        $this->Evaluate();
    }

    public function SetNightSetback(bool $Active)
    {
        $this->SetValue('NightSetbackActive', $Active);
        $this->Evaluate();
    }

    public function ScheduleAction(int $ActionID)
    {
        // Ein Schaltpunkt beendet eine Handänderung "bis zum nächsten Schaltpunkt"
        $override = $this->GetOverride();
        if ($override !== null && ($override['until'] ?? 0) === 0) {
            $this->ClearOverride();
        }
        $this->Evaluate();
    }

    public function GetState(): array
    {
        return $this->BuildTileState();
    }

    public function GetScheduleEventIDs(): array
    {
        $ids = [];
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $obj = IPS_GetObject($child);
            if ($obj['ObjectType'] === OBJECTTYPE_EVENT && strpos($obj['ObjectIdent'], 'Plan_') === 0) {
                $ids[] = $child;
            }
        }
        return $ids;
    }

    public function TestSend()
    {
        $this->WriteAttributeString('LastSent', '{}');
        $this->Evaluate();
        echo 'Sollwert ' . number_format((float) $this->GetValue('TargetTemperature'), 1, ',', '') . ' °C wurde an alle Geräte gesendet.';
    }

    // ---------------------------------------------------------------
    // Zentrale Auswertung
    // ---------------------------------------------------------------

    public function Evaluate()
    {
        $now = time();
        $boostUntil = $this->ReadAttributeInteger('BoostUntil');
        if ($boostUntil > 0 && $now >= $boostUntil) {
            $this->WriteAttributeInteger('BoostUntil', 0);
            $boostUntil = 0;
        }

        $plan = $this->GetPlanState($now);
        $override = $this->GetOverride();
        if ($override !== null) {
            $expired = ($override['until'] > 0 && $now >= $override['until'])
                || ($override['until'] === 0 && $plan !== null && $plan['last'] > $override['planLast']);
            if ($expired) {
                $this->ClearOverride();
                $override = null;
            }
        }

        $z = $this->ReadZentrale();
        $window = $this->GetWindowEffective();
        $result = $this->DecideTarget($now, $plan, $override, $boostUntil, $z, $window);

        $target = $result['temp'];
        if ($result['level'] !== 'off') {
            // Frostschutz als Untergrenze, außer bei Aus
            $target = $this->Clamp(max($target, (float) $this->GetValue('FrostTemp')));
        }

        $this->SetValueIfChanged('TargetTemperature', $target);
        $this->SetValueIfChanged('Mode', $result['mode']);
        $this->SetValueIfChanged('Reason', $result['reason']);
        $this->SetValueIfChanged('NextSwitch', $this->FormatNext($plan));
        $this->SetValueIfChanged('BoostRemaining', $boostUntil > 0 ? (int) ceil(($boostUntil - $now) / 60) : 0);

        $this->TrackTarget($target);
        $this->SendTarget($target);
        $this->CheckNotifications();
        $this->PushTile();
    }

    public function FlushPending()
    {
        $this->SetTimerInterval('SendTimer', 0);
        $this->SendTarget((float) $this->GetValue('TargetTemperature'));
    }

    public function WindowSettled()
    {
        $this->SetTimerInterval('WindowTimer', 0);
        $raw = $this->ReadWindowRaw();
        if ($raw !== $this->ReadAttributeInteger('WindowStable')) {
            $this->WriteAttributeInteger('WindowStable', $raw);
            $this->WriteAttributeInteger('WindowSince', time());
            $this->WriteAttributeBoolean('WindowNotified', false);
        }
        $this->SetValueIfChanged('WindowState', $raw);
        $this->Evaluate();
    }

    private function DecideTarget(int $now, ?array $plan, ?array $override, int $boostUntil, array $z, array $window): array
    {
        $temp = function (int $mode): float {
            return $mode === self::MODE_OFF ? $this->ReadPropertyFloat('OffTemperature') : (float) $this->GetValue(self::MODE_TEMP_IDENT[$mode]);
        };
        $hhmm = static function (int $ts): string {
            return date('H:i', $ts);
        };
        $untilText = function (?array $plan, ?array $override) use ($hhmm): string {
            if ($override !== null && $override['until'] > 0) {
                return 'bis ' . $hhmm($override['until']);
            }
            return $plan !== null && $plan['next'] > 0 ? 'bis ' . $hhmm($plan['next']) : 'bis auf Weiteres';
        };

        // Grundmodus aus dem Plan (inkl. Vorheizen) für Anzeige und Rückfall
        $planMode = $plan !== null ? $plan['action'] : self::MODE_COMFORT;
        $planReason = $plan !== null ? 'Wochenplan „' . $plan['name'] . '“' : 'Kein Wochenplan, Komfort';
        if ($plan !== null && $this->GetValue('PreheatEnabled') && $plan['nextAction'] !== null && $plan['next'] > 0) {
            $diff = $temp($plan['nextAction']) - $temp($planMode);
            if ($diff > 0.2) {
                $rate = max(0.2, $this->ReadAttributeFloat('HeatRate'));
                $lead = (int) min($this->ReadPropertyInteger('PreheatMaxHours') * 3600, ($diff / $rate) * 3600);
                if ($now >= $plan['next'] - $lead) {
                    $planMode = $plan['nextAction'];
                    $planReason = 'Vorheizen für ' . self::MODE_NAMES[$planMode] . ' um ' . $hhmm($plan['next']);
                }
            }
        }

        // 1. Aus von Hand
        if ($override !== null && $override['kind'] === 'mode' && $override['mode'] === self::MODE_OFF) {
            return ['mode' => self::MODE_OFF, 'temp' => $temp(self::MODE_OFF), 'reason' => 'Manuell aus, ' . $untilText($plan, $override), 'level' => 'off'];
        }
        // 2. Fenster / Lüftung
        if ($window['state'] > 0) {
            $t = $window['state'] === 1 ? (float) $this->GetValue('WindowTiltTemp') : (float) $this->GetValue('WindowOpenTemp');
            $mins = $window['since'] > 0 ? (int) floor(($now - $window['since']) / 60) : 0;
            $reason = $window['vent'] ? 'Lüftung angefordert' : ('Fenster ' . ($window['state'] === 1 ? 'gekippt' : 'offen') . ' seit ' . $mins . ' min');
            return ['mode' => $this->DisplayMode($planMode, $override), 'temp' => $t, 'reason' => $reason, 'level' => 'window'];
        }
        // 3. Sommerbetrieb
        if ($z['summer']) {
            return ['mode' => self::MODE_OFF, 'temp' => $temp(self::MODE_OFF), 'reason' => 'Sommerbetrieb', 'level' => 'off'];
        }
        // 4. Boost
        if ($boostUntil > $now) {
            $rest = (int) ceil(($boostUntil - $now) / 60);
            return ['mode' => self::MODE_BOOST, 'temp' => $temp(self::MODE_BOOST), 'reason' => 'Boost, noch ' . $rest . ' min', 'level' => 'boost'];
        }
        // 5. Handänderung
        if ($override !== null) {
            if ($override['kind'] === 'temp') {
                return ['mode' => $planMode, 'temp' => (float) $override['temp'], 'reason' => 'Handänderung, ' . $untilText($plan, $override), 'level' => 'override'];
            }
            $m = (int) $override['mode'];
            return ['mode' => $m, 'temp' => $temp($m), 'reason' => 'Manuell ' . self::MODE_NAMES[$m] . ', ' . $untilText($plan, $override), 'level' => 'override'];
        }
        // 6. Urlaub
        if ($z['vacation']) {
            $reason = 'Urlaub' . ($z['vacationEnd'] > 0 ? ' bis ' . date('d.m.', $z['vacationEnd']) : '');
            return ['mode' => self::MODE_AWAY, 'temp' => (float) $this->GetValue('VacationTemp'), 'reason' => $reason, 'level' => 'vacation'];
        }
        // 7. Abwesend
        if ($this->GetValue('AwayModeActive') || $z['away']) {
            $reason = $this->GetValue('AwayModeActive') ? 'Abwesenheitsmodus' : 'Niemand zu Hause';
            return ['mode' => self::MODE_AWAY, 'temp' => $temp(self::MODE_AWAY), 'reason' => $reason, 'level' => 'away'];
        }
        // 8. Nachtabsenkung
        if ($this->GetValue('NightSetbackActive') && $this->InNightWindow($now)) {
            return ['mode' => self::MODE_ECO, 'temp' => (float) $this->GetValue('NightTemp'), 'reason' => 'Nachtabsenkung', 'level' => 'night'];
        }
        // 9. Wochenplan
        return ['mode' => $planMode, 'temp' => $temp($planMode), 'reason' => $planReason, 'level' => 'plan'];
    }

    private function DisplayMode(int $planMode, ?array $override): int
    {
        if ($override !== null && $override['kind'] === 'mode') {
            return (int) $override['mode'];
        }
        return $planMode;
    }

    // ---------------------------------------------------------------
    // Handänderung / Override
    // ---------------------------------------------------------------

    private function SetOverride(array $data): void
    {
        $now = time();
        $plan = $this->GetPlanState($now);
        $data['until'] = $this->ReadPropertyString('OverrideMode') === 'duration'
            ? $now + max(5, $this->ReadPropertyInteger('OverrideMinutes')) * 60
            : 0;
        $data['planLast'] = $plan !== null ? $plan['last'] : 0;
        $this->WriteAttributeString('Override', json_encode($data));
    }

    private function GetOverride(): ?array
    {
        $raw = $this->ReadAttributeString('Override');
        if ($raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        $data['until'] = (int) ($data['until'] ?? 0);
        $data['planLast'] = (int) ($data['planLast'] ?? 0);
        return $data;
    }

    private function ClearOverride(): void
    {
        $this->WriteAttributeString('Override', '');
    }

    private function HandleDeviceSetpoint(array $device, float $value): void
    {
        $sent = json_decode($this->ReadAttributeString('LastSent'), true) ?: [];
        $last = $sent[$device['key']] ?? null;
        $target = (float) $this->GetValue('TargetTemperature');
        $tol = max(0.25, $this->ReadPropertyFloat('TemperatureStep') / 2);

        if (abs($value - $target) < $tol) {
            return; // Echo unseres Werts
        }
        if ($last !== null && (time() - (int) $last['time']) < 15) {
            return; // Gerät quittiert gerade
        }
        if ($value <= $this->ReadPropertyFloat('OffTemperature') + 0.01 && $this->GetWindowEffective()['state'] > 0) {
            return; // Fensterfunktion des Thermostats selbst
        }

        if ($this->GetValue('ManualLocked')) {
            $this->SendDebug('Sperre', $device['name'] . ': Handänderung auf ' . $value . ' zurückgesetzt', 0);
            unset($sent[$device['key']]);
            $this->WriteAttributeString('LastSent', json_encode($sent));
            $this->SendTarget($target);
            return;
        }
        $this->SendDebug('Handänderung', $device['name'] . ': ' . $value, 0);
        $this->SetOverride(['kind' => 'temp', 'temp' => $this->Clamp($this->RoundStep($value)), 'source' => $device['key']]);
        $this->Evaluate();
    }

    // ---------------------------------------------------------------
    // Senden an Geräte (Funk schonend)
    // ---------------------------------------------------------------

    private function SendTarget(float $target): void
    {
        $sent = json_decode($this->ReadAttributeString('LastSent'), true) ?: [];
        $interval = max(0, $this->ReadPropertyInteger('SendInterval'));
        $now = time();
        $wait = 0;
        $leadingOnly = $this->ReadPropertyString('SendTo') === 'leading';
        $devices = $this->GetDevices();
        $hasLeading = count(array_filter($devices, static function ($d) {
            return $d['leading'];
        })) > 0;

        if ($this->DutyCycleTooHigh()) {
            $this->SendDebug('Duty Cycle', 'zu hoch, Senden in 60 s', 0);
            $this->SetTimerInterval('SendTimer', 60 * 1000);
            return;
        }

        foreach ($devices as $device) {
            if ($leadingOnly && $hasLeading && !$device['leading']) {
                continue;
            }
            $key = $device['key'];
            $last = $sent[$key] ?? null;
            $current = $device['setVar'] > 0 ? (float) GetValue($device['setVar']) : null;

            if ($last !== null && abs((float) $last['value'] - $target) < 0.01 && ($current === null || abs($current - $target) < 0.05)) {
                continue;
            }
            if ($current !== null && abs($current - $target) < 0.05 && !$this->NeedsManualMode($device)) {
                $sent[$key] = ['value' => $target, 'time' => $now];
                continue;
            }
            if ($last !== null && ($now - (int) $last['time']) < $interval) {
                $wait = max($wait, $interval - ($now - (int) $last['time']));
                continue;
            }
            if ($this->WriteSetpoint($device, $target)) {
                $sent[$key] = ['value' => $target, 'time' => $now];
            } else {
                $wait = max($wait, 60);
            }
        }
        $this->WriteAttributeString('LastSent', json_encode($sent));
        $this->SetTimerInterval('SendTimer', $wait > 0 ? ($wait + 1) * 1000 : 0);
    }

    private function NeedsManualMode(array $device): bool
    {
        if (!$this->ReadPropertyBoolean('ForceManualMode') || $device['modeVar'] <= 0) {
            return false;
        }
        // HmIP: SET_POINT_MODE 1 = Manu; HM: CONTROL_MODE 1 = Manu
        return (int) GetValue($device['modeVar']) !== 1;
    }

    private function WriteSetpoint(array $device, float $t): bool
    {
        $force = $this->ReadPropertyBoolean('ForceManualMode');
        $ok = false;
        try {
            switch ($device['kind']) {
                case 'hmip':
                    if ($force && $this->NeedsManualMode($device)) {
                        @HM_WriteValueInteger($device['inst'], 'CONTROL_MODE', 1);
                    }
                    $ok = (bool) @HM_WriteValueFloat($device['inst'], 'SET_POINT_TEMPERATURE', $t);
                    break;
                case 'hm':
                    $ok = (bool) @HM_WriteValueFloat($device['inst'], $force ? 'MANU_MODE' : 'SET_TEMPERATURE', $t);
                    break;
                default:
                    $ok = (bool) @RequestAction($device['setVar'], $t);
            }
        } catch (Throwable $e) {
            $this->LogMessage($device['name'] . ': ' . $e->getMessage(), KL_WARNING);
            $ok = false;
        }
        $this->SendDebug('Senden', $device['name'] . ' → ' . $t . ($ok ? ' ok' : ' FEHLER'), 0);
        if (!$ok) {
            $this->LogMessage('Sollwert an ' . $device['name'] . ' konnte nicht gesendet werden', KL_WARNING);
        }
        return $ok;
    }

    // ---------------------------------------------------------------
    // Geräte erkennen (Homematic / Homematic IP / Variable)
    // ---------------------------------------------------------------

    private function ResolveDevice(int $objectID): ?array
    {
        if ($objectID <= 0 || !IPS_ObjectExists($objectID)) {
            return null;
        }
        $inst = 0;
        $setVar = 0;
        if (IPS_VariableExists($objectID)) {
            $parent = IPS_GetParent($objectID);
            if ($this->IsHomematicInstance($parent)) {
                $inst = $parent;
            } else {
                $setVar = $objectID;
            }
        } elseif (IPS_InstanceExists($objectID)) {
            $inst = $objectID;
        }

        $device = [
            'inst' => 0, 'kind' => 'var', 'kindLabel' => 'Variable', 'setVar' => $setVar, 'actVar' => 0, 'humVar' => 0,
            'valveVar' => 0, 'valveScale' => 1.0, 'modeVar' => 0, 'lowbatVar' => 0, 'unreachVar' => 0
        ];
        if ($inst === 0) {
            return $setVar > 0 ? $device : null;
        }

        // Kanal mit Sollwert suchen: gewählte Instanz zuerst, dann Geschwisterkanäle gleicher Seriennummer
        $channels = array_merge([$inst], $this->GetSiblingChannels($inst));
        foreach ($channels as $ch) {
            if ($id = $this->Child($ch, 'SET_POINT_TEMPERATURE')) {
                $device = array_merge($device, [
                    'inst' => $ch, 'kind' => 'hmip', 'kindLabel' => 'Homematic IP', 'setVar' => $id,
                    'actVar' => $this->Child($ch, 'ACTUAL_TEMPERATURE'), 'humVar' => $this->Child($ch, 'HUMIDITY'),
                    'valveVar' => $this->Child($ch, 'LEVEL'), 'valveScale' => 100.0, 'modeVar' => $this->Child($ch, 'SET_POINT_MODE')
                ]);
                break;
            }
            if ($id = $this->Child($ch, 'SET_TEMPERATURE')) {
                $device = array_merge($device, [
                    'inst' => $ch, 'kind' => 'hm', 'kindLabel' => 'Homematic', 'setVar' => $id,
                    'actVar' => $this->Child($ch, 'ACTUAL_TEMPERATURE'), 'humVar' => $this->Child($ch, 'ACTUAL_HUMIDITY'),
                    'valveVar' => $this->Child($ch, 'VALVE_STATE'), 'valveScale' => 1.0, 'modeVar' => $this->Child($ch, 'CONTROL_MODE')
                ]);
                break;
            }
        }
        if ($device['inst'] === 0) {
            $this->LogMessage('Kein Thermostat-Kanal gefunden für #' . $objectID, KL_WARNING);
            return null;
        }
        // Batterie / Erreichbarkeit (meist Kanal 0)
        foreach ($channels as $ch) {
            $device['lowbatVar'] = $device['lowbatVar'] ?: ($this->Child($ch, 'LOW_BAT') ?: $this->Child($ch, 'LOWBAT'));
            $device['unreachVar'] = $device['unreachVar'] ?: $this->Child($ch, 'UNREACH');
        }
        return $device;
    }

    private function IsHomematicInstance(int $id): bool
    {
        if ($id <= 0 || !IPS_InstanceExists($id)) {
            return false;
        }
        // HomeMatic-Geräteinstanz: bekannte Modul-GUID oder Eigenschaft "Address" (SERIENNUMMER:KANAL)
        return IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === self::HM_DEVICE_GUID
            || strpos((string) @IPS_GetProperty($id, 'Address'), ':') !== false;
    }

    private function GetSiblingChannels(int $inst): array
    {
        if (!$this->IsHomematicInstance($inst)) {
            return [];
        }
        $address = (string) @IPS_GetProperty($inst, 'Address');
        $serial = explode(':', $address)[0];
        if ($serial === '') {
            return [];
        }
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(IPS_GetInstance($inst)['ModuleInfo']['ModuleID']) as $id) {
            if ($id !== $inst && strpos((string) @IPS_GetProperty($id, 'Address'), $serial . ':') === 0) {
                $result[] = $id;
            }
        }
        return $result;
    }

    private function Child(int $parent, string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $parent);
        return $id ? (int) $id : 0;
    }

    private function GetDevices(): array
    {
        return json_decode($this->ReadAttributeString('DeviceMap'), true) ?: [];
    }

    private function ReadValve(array $device): int
    {
        if ($device['valveVar'] <= 0 || !IPS_VariableExists($device['valveVar'])) {
            return 0;
        }
        return (int) round((float) GetValue($device['valveVar']) * (float) $device['valveScale']);
    }

    private function DeviceStatusText(array $device): string
    {
        $parts = [];
        if ($device['lowbatVar'] > 0 && GetValue($device['lowbatVar'])) {
            $parts[] = 'Batterie schwach';
        }
        if ($device['unreachVar'] > 0 && GetValue($device['unreachVar'])) {
            $parts[] = 'nicht erreichbar';
        }
        return $parts ? implode(', ', $parts) : 'ok';
    }

    // ---------------------------------------------------------------
    // Messwerte
    // ---------------------------------------------------------------

    private function UpdateMeasurements(): void
    {
        $devices = $this->GetDevices();
        $temps = [];
        $leadTemps = [];
        $hums = [];
        $valves = [];
        $problems = [];

        foreach ($devices as $index => $d) {
            if ($d['actVar'] > 0 && IPS_VariableExists($d['actVar'])) {
                $v = (float) GetValue($d['actVar']);
                $temps[] = $v;
                if ($d['leading']) {
                    $leadTemps[] = $v;
                }
            }
            if ($d['humVar'] > 0 && IPS_VariableExists($d['humVar'])) {
                $hums[] = (float) GetValue($d['humVar']);
            }
            if ($d['valveVar'] > 0) {
                $valve = $this->ReadValve($d);
                $valves[] = $valve;
                $ident = 'Valve_' . substr($d['key'], 1);
                if (@$this->GetIDForIdent($ident)) {
                    $this->SetValueIfChanged($ident, $valve);
                }
            }
            $status = $this->DeviceStatusText($d);
            if ($status !== 'ok') {
                $problems[] = $d['name'] . ': ' . $status;
            }
        }
        foreach (json_decode($this->ReadPropertyString('TemperatureSensors'), true) ?: [] as $row) {
            $vid = (int) ($row['VariableID'] ?? 0);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $temps[] = (float) GetValue($vid);
            }
        }

        $room = $this->AggregateTemperature($temps, $leadTemps);
        if ($room !== null) {
            $this->SetValueIfChanged('CurrentTemperature', round($room, 1));
        }
        if ($hums) {
            $this->SetValueIfChanged('Humidity', round(array_sum($hums) / count($hums), 0));
        }
        $this->SetValueIfChanged('ValveAverage', $valves ? (int) round(array_sum($valves) / count($valves)) : 0);
        $this->SetValueIfChanged('ValveMax', $valves ? max($valves) : 0);
        $this->SetValueIfChanged('DeviceStatus', $problems ? implode('; ', $problems) : 'Alle Geräte ok');
    }

    private function AggregateTemperature(array $temps, array $leadTemps): ?float
    {
        // Ausreißer (> 3 K vom Median) verwerfen
        if (!$temps) {
            return null;
        }
        $median = $this->Median($temps);
        $temps = array_values(array_filter($temps, static function ($t) use ($median) {
            return abs($t - $median) <= 3.0;
        }));
        switch ($this->ReadPropertyString('RoomTemperatureMode')) {
            case 'leading':
                return $leadTemps ? array_sum($leadTemps) / count($leadTemps) : array_sum($temps) / count($temps);
            case 'median':
                return $this->Median($temps);
            case 'min':
                return min($temps);
            default:
                return array_sum($temps) / count($temps);
        }
    }

    private function Median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        return $n % 2 ? (float) $values[$mid] : ((float) $values[$mid - 1] + (float) $values[$mid]) / 2;
    }

    // ---------------------------------------------------------------
    // Fenster
    // ---------------------------------------------------------------

    private function GetWindowVariables(): array
    {
        $list = [];
        foreach (json_decode($this->ReadPropertyString('WindowContacts'), true) ?: [] as $row) {
            $oid = (int) ($row['ObjectID'] ?? 0);
            if ($oid <= 0 || !IPS_ObjectExists($oid)) {
                continue;
            }
            $var = IPS_VariableExists($oid) ? $oid : $this->Child($oid, 'STATE');
            if ($var > 0) {
                $list[] = ['var' => $var, 'handle' => ($row['Kind'] ?? 'auto') === 'handle'];
            }
        }
        return $list;
    }

    private function ReadWindowRaw(): int
    {
        $state = 0;
        foreach ($this->GetWindowVariables() as $c) {
            $v = GetValue($c['var']);
            if (is_bool($v)) {
                $s = $v ? 2 : 0;
            } else {
                $n = (int) $v;
                // Drehgriff: 0 zu, 1 gekippt, 2 offen. Kontakt: 0 zu, 1 offen.
                $s = $n <= 0 ? 0 : ($n >= 2 ? 2 : ($c['handle'] ? 1 : 2));
            }
            $state = max($state, $s);
        }
        return $state;
    }

    private function UpdateWindowRaw(): void
    {
        $raw = $this->ReadWindowRaw();
        $stable = $this->ReadAttributeInteger('WindowStable');
        if ($raw === $stable) {
            $this->SetTimerInterval('WindowTimer', 0);
            $this->PushTile();
            return;
        }
        $delay = $raw > $stable ? $this->ReadPropertyInteger('WindowOpenDelay') : $this->ReadPropertyInteger('WindowCloseDelay');
        if ($delay <= 0) {
            $this->WindowSettled();
            return;
        }
        $this->SetTimerInterval('WindowTimer', $delay * 1000);
    }

    private function GetWindowEffective(): array
    {
        $vent = $this->ReadPropertyInteger('VentilationVariable');
        if ($vent > 0 && IPS_VariableExists($vent) && GetValue($vent)) {
            return ['state' => 2, 'since' => 0, 'vent' => true];
        }
        if (!$this->GetValue('WindowMonitoring')) {
            return ['state' => 0, 'since' => 0, 'vent' => false];
        }
        return ['state' => $this->ReadAttributeInteger('WindowStable'), 'since' => $this->ReadAttributeInteger('WindowSince'), 'vent' => false];
    }

    // ---------------------------------------------------------------
    // Wochenpläne
    // ---------------------------------------------------------------

    private function SyncPlans(): void
    {
        $wanted = [];
        foreach (json_decode($this->ReadPropertyString('Plans'), true) ?: [] as $row) {
            $name = trim((string) ($row['Name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $ident = 'Plan_' . substr(md5($name), 0, 10);
            $wanted[$ident] = ['name' => $name, 'type' => ($row['Type'] ?? 'normal') === 'holiday' ? 'holiday' : 'normal'];
        }

        foreach ($this->GetScheduleEventIDs() as $eid) {
            if (!array_key_exists(IPS_GetObject($eid)['ObjectIdent'], $wanted)) {
                IPS_DeleteEvent($eid);
            }
        }

        $pos = 100;
        foreach ($wanted as $ident => $info) {
            $eid = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            $isNew = false;
            if (!$eid) {
                $eid = IPS_CreateEvent(2);
                IPS_SetParent($eid, $this->InstanceID);
                IPS_SetIdent($eid, $ident);
                $isNew = true;
            }
            IPS_SetName($eid, 'Wochenplan ' . $info['name'] . ($info['type'] === 'holiday' ? ' (Feiertag)' : ''));
            IPS_SetInfo($eid, $info['type']);
            IPS_SetPosition($eid, $pos++);
            foreach ([0, 1, 2, 3, 4] as $aid) {
                IPS_SetEventScheduleAction($eid, $aid, self::MODE_NAMES[$aid], self::MODE_COLORS[$aid], 'RKP_ScheduleAction(' . $this->InstanceID . ', ' . $aid . ');');
            }
            if ($isNew) {
                $this->FillDefaultSchedule($eid, $info['type']);
                IPS_SetEventActive($eid, true);
            }
        }
    }

    private function FillDefaultSchedule(int $eid, string $type): void
    {
        $groups = $type === 'holiday'
            ? [[127, [[0, 0, 2], [7, 30, 1], [22, 30, 2]]]]
            : [
                [31, [[0, 0, 2], [6, 0, 1], [8, 0, 3], [16, 0, 1], [22, 0, 2]]],
                [96, [[0, 0, 2], [7, 30, 1], [22, 30, 2]]]
            ];
        foreach ($groups as $gid => [$days, $points]) {
            IPS_SetEventScheduleGroup($eid, $gid, $days);
            foreach ($points as $pid => [$h, $m, $aid]) {
                IPS_SetEventScheduleGroupPoint($eid, $gid, $pid, $h, $m, 0, $aid);
            }
        }
    }

    /**
     * Liefert den aktuell gültigen Planzustand:
     * action, last (Zeit des letzten Schaltpunkts), nextAction, next, name
     */
    private function GetPlanState(int $now): ?array
    {
        $z = $this->ReadZentrale();
        $events = [];
        foreach ($this->GetScheduleEventIDs() as $eid) {
            $event = IPS_GetEvent($eid);
            if (!$event['EventActive']) {
                continue;
            }
            $type = IPS_GetObject($eid)['ObjectInfo'] === 'holiday' ? 'holiday' : 'normal';
            $events[] = ['id' => $eid, 'type' => $type, 'event' => $event];
        }
        $holidayPlans = array_filter($events, static function ($e) {
            return $e['type'] === 'holiday';
        });
        $use = ($z['holiday'] && $holidayPlans) ? $holidayPlans : array_filter($events, static function ($e) {
            return $e['type'] === 'normal';
        });

        $best = null;
        foreach ($use as $e) {
            $state = $this->EvaluateSchedule($e['event'], $now);
            if ($state === null) {
                continue;
            }
            if ($best === null || $state['last'] > $best['last']) {
                $best = $state + ['name' => trim(str_replace(['Wochenplan ', ' (Feiertag)'], '', IPS_GetName($e['id'])))];
            }
        }
        return $best;
    }

    private function EvaluateSchedule(array $event, int $now): ?array
    {
        $pointsOn = function (int $dayStart) use ($event): array {
            $bit = 1 << ((int) date('N', $dayStart) - 1);
            foreach ($event['ScheduleGroups'] as $group) {
                if ($group['Days'] & $bit) {
                    $list = [];
                    [$y, $mo, $da] = explode('-', date('Y-m-d', $dayStart));
                    foreach ($group['Points'] as $p) {
                        $list[] = [
                            // mktime statt Addition: korrekt auch an Tagen der Zeitumstellung
                            'time'   => mktime((int) $p['Start']['Hour'], (int) $p['Start']['Minute'], (int) $p['Start']['Second'], (int) $mo, (int) $da, (int) $y),
                            'action' => (int) $p['ActionID']
                        ];
                    }
                    usort($list, static function ($a, $b) {
                        return $a['time'] <=> $b['time'];
                    });
                    return $list;
                }
            }
            return [];
        };

        $today = strtotime('today', $now);
        $last = null;
        $next = null;
        for ($d = 0; $d >= -7 && $last === null; $d--) {
            $day = strtotime(($d === 0 ? '+0' : (string) $d) . ' days', $today);
            foreach (array_reverse($pointsOn($day)) as $p) {
                if ($p['time'] <= $now) {
                    $last = $p;
                    break;
                }
            }
        }
        for ($d = 0; $d <= 7 && $next === null; $d++) {
            $day = strtotime('+' . $d . ' days', $today);
            foreach ($pointsOn($day) as $p) {
                if ($p['time'] > $now) {
                    $next = $p;
                    break;
                }
            }
        }
        if ($last === null) {
            return null;
        }
        return [
            'action'     => $last['action'],
            'last'       => $last['time'],
            'nextAction' => $next['action'] ?? null,
            'next'       => $next['time'] ?? 0
        ];
    }

    private function FormatNext(?array $plan): string
    {
        if ($plan === null || $plan['next'] <= 0 || $plan['nextAction'] === null) {
            return '–';
        }
        $m = (int) $plan['nextAction'];
        $t = $m === self::MODE_OFF ? 'Aus' : number_format((float) $this->GetValue(self::MODE_TEMP_IDENT[$m]), 1, ',', '') . ' °C';
        $day = date('Y-m-d', $plan['next']) === date('Y-m-d') ? '' : date('D ', $plan['next']);
        $day = strtr($day, ['Mon' => 'Mo', 'Tue' => 'Di', 'Wed' => 'Mi', 'Thu' => 'Do', 'Fri' => 'Fr', 'Sat' => 'Sa', 'Sun' => 'So']);
        return $day . date('H:i', $plan['next']) . ' → ' . self::MODE_NAMES[$m] . ($m === self::MODE_OFF ? '' : ' ' . $t);
    }

    private function InNightWindow(int $now): bool
    {
        $from = trim($this->ReadPropertyString('NightFrom'));
        $to = trim($this->ReadPropertyString('NightTo'));
        if ($from === '' || $to === '') {
            return true; // wie AHC: Schalter allein entscheidet
        }
        $f = $this->Minutes($from);
        $t = $this->Minutes($to);
        $n = (int) date('G', $now) * 60 + (int) date('i', $now);
        return $f <= $t ? ($n >= $f && $n < $t) : ($n >= $f || $n < $t);
    }

    private function Minutes(string $hhmm): int
    {
        $parts = explode(':', $hhmm);
        return ((int) ($parts[0] ?? 0)) * 60 + (int) ($parts[1] ?? 0);
    }

    // ---------------------------------------------------------------
    // Zentrale
    // ---------------------------------------------------------------

    private function GetZentrale(): int
    {
        $zid = $this->ReadPropertyInteger('ZentraleID');
        if ($zid > 0 && IPS_InstanceExists($zid) && IPS_GetInstance($zid)['ModuleInfo']['ModuleID'] === self::ZENTRALE_GUID) {
            return $zid;
        }
        return 0;
    }

    private function ReadZentrale(): array
    {
        $result = ['away' => false, 'vacation' => false, 'vacationEnd' => 0, 'summer' => false, 'holiday' => false];
        $zid = $this->GetZentrale();
        if ($zid === 0) {
            return $result;
        }
        $get = function (string $ident) use ($zid) {
            $vid = @IPS_GetObjectIDByIdent($ident, $zid);
            return $vid ? GetValue($vid) : null;
        };
        $result['away'] = (bool) $get('AwayEffective');
        $result['vacation'] = (bool) $get('VacationEffective');
        $result['vacationEnd'] = (int) $get('VacationEnd');
        $result['summer'] = (bool) $get('SummerEffective');
        $result['holiday'] = (bool) $get('HolidayToday');
        return $result;
    }

    private function DutyCycleTooHigh(): bool
    {
        $zid = $this->GetZentrale();
        return $zid > 0 && function_exists('RKZ_DutyCycleTooHigh') && @RKZ_DutyCycleTooHigh($zid);
    }

    private function Notify(string $text): void
    {
        $title = 'Heizung ' . IPS_GetName($this->InstanceID);
        $zid = $this->GetZentrale();
        if ($zid > 0 && function_exists('RKZ_Notify')) {
            @RKZ_Notify($zid, $title, $text);
        } else {
            $this->LogMessage($title . ': ' . $text, KL_NOTIFY);
        }
    }

    // ---------------------------------------------------------------
    // Lernendes Vorheizen, Meldungen
    // ---------------------------------------------------------------

    private function TrackTarget(float $target): void
    {
        $now = time();
        $lastTarget = $this->ReadAttributeFloat('LastTarget');
        $current = (float) $this->GetValue('CurrentTemperature');

        if (abs($target - $lastTarget) >= 0.01) {
            $this->WriteAttributeFloat('LastTarget', $target);
            $this->WriteAttributeInteger('TargetSince', $now);
            $this->WriteAttributeBoolean('TargetNotified', false);
            // Aufheizphase starten, wenn deutlich höher
            $run = ($target - $current >= 1.0) ? ['start' => $now, 'from' => $current, 'to' => $target] : null;
            $this->WriteAttributeString('HeatRun', $run ? json_encode($run) : '');
            return;
        }

        $run = json_decode($this->ReadAttributeString('HeatRun'), true);
        if (is_array($run)) {
            $hours = ($now - (int) $run['start']) / 3600;
            if ($current >= (float) $run['to'] - 0.2 && $hours > 0.1) {
                $measured = ($current - (float) $run['from']) / $hours;
                $rate = 0.7 * $this->ReadAttributeFloat('HeatRate') + 0.3 * $measured;
                $this->WriteAttributeFloat('HeatRate', max(0.2, min(6.0, $rate)));
                $this->WriteAttributeString('HeatRun', '');
                $this->SendDebug('Vorheizen', 'Aufheizrate ' . round($rate, 2) . ' K/h', 0);
            } elseif ($hours > 6) {
                $this->WriteAttributeString('HeatRun', '');
            }
        }
    }

    private function CheckNotifications(): void
    {
        $now = time();
        // Fenster zu lange offen
        $reminder = $this->ReadPropertyInteger('WindowReminder');
        $window = $this->GetWindowEffective();
        if ($reminder > 0 && $window['state'] > 0 && !$window['vent'] && !$this->ReadAttributeBoolean('WindowNotified')
            && $window['since'] > 0 && ($now - $window['since']) >= $reminder * 60) {
            $this->Notify('Fenster seit ' . $reminder . ' min ' . ($window['state'] === 1 ? 'gekippt' : 'offen'));
            $this->WriteAttributeBoolean('WindowNotified', true);
        }
        // Ziel nicht erreicht
        $hours = $this->ReadPropertyInteger('NotifyTargetHours');
        $target = (float) $this->GetValue('TargetTemperature');
        $current = (float) $this->GetValue('CurrentTemperature');
        if ($hours > 0 && !$this->ReadAttributeBoolean('TargetNotified') && $target - $current > 1.0
            && ($now - $this->ReadAttributeInteger('TargetSince')) > $hours * 3600 && $window['state'] === 0) {
            $this->Notify('Zieltemperatur ' . number_format($target, 1, ',', '') . ' °C seit ' . $hours . ' h nicht erreicht (Ist ' . number_format($current, 1, ',', '') . ' °C)');
            $this->WriteAttributeBoolean('TargetNotified', true);
        }
        // Batterie / Funk: einmal pro Tag und Gerät
        if ($this->ReadPropertyBoolean('NotifyDevices')) {
            $done = json_decode($this->ReadAttributeString('DeviceNotified'), true) ?: [];
            $today = date('Y-m-d');
            foreach ($this->GetDevices() as $d) {
                $status = $this->DeviceStatusText($d);
                if ($status !== 'ok' && ($done[$d['key']] ?? '') !== $today) {
                    $this->Notify($d['name'] . ': ' . $status);
                    $done[$d['key']] = $today;
                }
            }
            $this->WriteAttributeString('DeviceNotified', json_encode($done));
        }
    }

    // ---------------------------------------------------------------
    // Kachel
    // ---------------------------------------------------------------

    private function BuildTileState(): array
    {
        $temps = [];
        foreach (self::TEMP_VARS as $ident => [$name]) {
            $temps[] = ['ident' => $ident, 'name' => self::TEMP_SHORT[$ident], 'value' => (float) $this->GetValue($ident)];
        }
        $switches = [];
        foreach (self::SWITCH_VARS as $ident => [$name]) {
            $switches[] = ['ident' => $ident, 'name' => $name, 'value' => (bool) $this->GetValue($ident)];
        }
        $valves = [];
        foreach ($this->GetDevices() as $d) {
            $valves[] = [
                'name'   => $d['name'],
                'type'   => $d['kindLabel'],
                'valve'  => $d['valveVar'] > 0 ? $this->ReadValve($d) : null,
                'temp'   => $d['actVar'] > 0 ? (float) GetValue($d['actVar']) : null,
                'status' => $this->DeviceStatusText($d),
                'leading'=> $d['leading']
            ];
        }
        $override = $this->GetOverride();
        return [
            'name'        => IPS_GetName($this->InstanceID),
            'current'     => (float) $this->GetValue('CurrentTemperature'),
            'target'      => (float) $this->GetValue('TargetTemperature'),
            'humidity'    => (float) $this->GetValue('Humidity'),
            'mode'        => (int) $this->GetValue('Mode'),
            'reason'      => (string) $this->GetValue('Reason'),
            'next'        => (string) $this->GetValue('NextSwitch'),
            'boost'       => (int) $this->GetValue('BoostRemaining'),
            'boostMin'    => (int) $this->GetValue('BoostDuration'),
            'manual'      => $override !== null,
            'valveAvg'    => (int) $this->GetValue('ValveAverage'),
            'valveMax'    => (int) $this->GetValue('ValveMax'),
            'window'      => (int) $this->GetValue('WindowState'),
            'devices'     => $valves,
            'deviceStatus'=> (string) $this->GetValue('DeviceStatus'),
            'temps'       => $temps,
            'switches'    => $switches,
            'step'        => $this->ReadPropertyFloat('TemperatureStep'),
            'min'         => $this->ReadPropertyFloat('MinTemperature'),
            'max'         => $this->ReadPropertyFloat('MaxTemperature')
        ];
    }

    private function PushTile(): void
    {
        $this->UpdateVisualizationValue(json_encode($this->BuildTileState()));
    }

    // ---------------------------------------------------------------
    // Variablen und Profile
    // ---------------------------------------------------------------

    private function RegisterStatusVariables(): void
    {
        $this->RegisterVariableFloat('TargetTemperature', 'Solltemperatur', 'RKP.Temperature', 1);
        $this->EnableAction('TargetTemperature');
        $this->RegisterVariableFloat('CurrentTemperature', 'Aktuelle Temperatur', '~Temperature.Room', 2);
        $this->RegisterVariableFloat('Humidity', 'Luftfeuchte', '~Humidity.F', 3);
        $this->RegisterVariableInteger('Mode', 'Heizmodus', 'RKP.Mode', 4);
        $this->EnableAction('Mode');
        $this->RegisterVariableString('Reason', 'Aktiv wegen', '', 5);
        $this->RegisterVariableString('NextSwitch', 'Nächster Schaltpunkt', '', 6);
        $this->RegisterVariableInteger('BoostRemaining', 'Boost Restzeit', 'RKP.Minutes', 7);
        $this->RegisterVariableInteger('ValveAverage', 'Ventil Ø', '~Intensity.100', 8);
        $this->RegisterVariableInteger('ValveMax', 'Ventil max', '~Intensity.100', 9);
        $this->RegisterVariableInteger('WindowState', 'Fensterzustand', 'RKP.Window', 10);
        $this->RegisterVariableString('DeviceStatus', 'Gerätestatus', '', 11);

        foreach (self::TEMP_VARS as $ident => [$name, $default, $pos]) {
            $exists = (bool) @$this->GetIDForIdent($ident);
            $this->RegisterVariableFloat($ident, $name, 'RKP.Temperature', $pos);
            $this->EnableAction($ident);
            if (!$exists) {
                $this->SetValue($ident, $default);
            }
        }
        foreach (self::SWITCH_VARS as $ident => [$name, $default, $pos]) {
            $exists = (bool) @$this->GetIDForIdent($ident);
            $this->RegisterVariableBoolean($ident, $name, '~Switch', $pos);
            $this->EnableAction($ident);
            if (!$exists) {
                $this->SetValue($ident, $default);
            }
        }
        $exists = (bool) @$this->GetIDForIdent('BoostDuration');
        $this->RegisterVariableInteger('BoostDuration', 'Boost-Dauer', 'RKP.BoostDuration', 39);
        $this->EnableAction('BoostDuration');
        if (!$exists) {
            $this->SetValue('BoostDuration', 30);
        }
    }

    private function RegisterProfiles(): void
    {
        if (!IPS_VariableProfileExists('RKP.Temperature')) {
            IPS_CreateVariableProfile('RKP.Temperature', VARIABLETYPE_FLOAT);
            IPS_SetVariableProfileValues('RKP.Temperature', 4.5, 30, 0.5);
            IPS_SetVariableProfileDigits('RKP.Temperature', 1);
            IPS_SetVariableProfileText('RKP.Temperature', '', ' °C');
            IPS_SetVariableProfileIcon('RKP.Temperature', 'Temperature');
        }
        if (!IPS_VariableProfileExists('RKP.Mode')) {
            IPS_CreateVariableProfile('RKP.Mode', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('RKP.Mode', 'Radiator');
            foreach (self::MODE_NAMES as $i => $name) {
                IPS_SetVariableProfileAssociation('RKP.Mode', $i, $name, '', self::MODE_COLORS[$i]);
            }
        }
        if (!IPS_VariableProfileExists('RKP.Window')) {
            IPS_CreateVariableProfile('RKP.Window', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('RKP.Window', 'Window');
            IPS_SetVariableProfileAssociation('RKP.Window', 0, 'Geschlossen', '', 0x12A594);
            IPS_SetVariableProfileAssociation('RKP.Window', 1, 'Gekippt', '', 0x0EA5E9);
            IPS_SetVariableProfileAssociation('RKP.Window', 2, 'Offen', '', 0x0EA5E9);
        }
        if (!IPS_VariableProfileExists('RKP.BoostDuration')) {
            IPS_CreateVariableProfile('RKP.BoostDuration', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileValues('RKP.BoostDuration', 15, 120, 15);
            IPS_SetVariableProfileText('RKP.BoostDuration', '', ' min');
            IPS_SetVariableProfileIcon('RKP.BoostDuration', 'Clock');
        }
        if (!IPS_VariableProfileExists('RKP.Minutes')) {
            IPS_CreateVariableProfile('RKP.Minutes', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('RKP.Minutes', '', ' min');
            IPS_SetVariableProfileIcon('RKP.Minutes', 'Clock');
        }
    }

    // ---------------------------------------------------------------
    // Hilfen
    // ---------------------------------------------------------------

    private function SetTempVar(string $ident, float $value): void
    {
        $this->SetValue($ident, $this->Clamp($this->RoundStep($value), $ident === 'FrostTemp' || $ident === 'WindowOpenTemp' ? 4.5 : null));
        $this->Evaluate();
    }

    private function RoundStep(float $value): float
    {
        $step = max(0.1, $this->ReadPropertyFloat('TemperatureStep'));
        return round(round($value / $step) * $step, 2);
    }

    private function Clamp(float $value, ?float $min = null): float
    {
        $lo = $min ?? $this->ReadPropertyFloat('MinTemperature');
        return max($lo, min($this->ReadPropertyFloat('MaxTemperature'), $value));
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }
}
