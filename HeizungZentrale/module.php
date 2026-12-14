<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/HeizungHelper.php';

class HeizungZentrale extends IPSModule
{
    private const ROOM_GUID = '{A42F83FE-7952-4D82-BD58-305CCB2AC96B}';

    public function Create()
    {
        parent::Create();

        // Feiertage
        $this->RegisterPropertyString('Bundesland', '');
        $this->RegisterPropertyString('ExtraHolidays', '[]');

        // Standardtemperaturen (werden bei neuen Räumen übernommen)
        $this->RegisterPropertyFloat('DefFrost', 7.0);
        $this->RegisterPropertyFloat('DefAbwesend', 16.0);
        $this->RegisterPropertyFloat('DefEco', 18.0);
        $this->RegisterPropertyFloat('DefNacht', 17.0);
        $this->RegisterPropertyFloat('DefKomfort', 21.0);

        // Verhalten
        $this->RegisterPropertyInteger('BoostMinutes', 30);
        $this->RegisterPropertyInteger('OverrideMode', 0); // 0 = bis nächster Schaltpunkt, 1 = feste Dauer
        $this->RegisterPropertyInteger('OverrideMinutes', 120);
        $this->RegisterPropertyInteger('WindowDelayOpen', 60);
        $this->RegisterPropertyInteger('WindowDelayClose', 30);
        $this->RegisterPropertyFloat('MinTemp', 5.0);

        // Anwesenheit
        $this->RegisterPropertyInteger('PresenceID', 0);
        $this->RegisterPropertyBoolean('PresenceAutoAway', false);

        // Sommerabschaltung
        $this->RegisterPropertyInteger('OutdoorID', 0);
        $this->RegisterPropertyBoolean('SummerEnabled', false);
        $this->RegisterPropertyFloat('SummerThreshold', 16.0);
        $this->RegisterPropertyInteger('SummerDays', 3);

        // Urlaub
        $this->RegisterPropertyInteger('VacationPreheatHours', 3);

        // Funk: Duty Cycle der CCU (Variable in %), darüber senden die Räume nicht
        $this->RegisterPropertyInteger('DutyCycleID', 0);
        $this->RegisterPropertyInteger('DutyCycleLimit', 80);

        // Geräte-Erreichbarkeit: Störung, wenn ein Gerät länger nichts meldet (0 = aus)
        $this->RegisterPropertyInteger('DeviceTimeoutMinutes', 120);

        // Push-Nachrichten (ab Werk aus: ohne gewählte Visualisierung wird nichts gesendet)
        $this->RegisterPropertyInteger('NotifyVisuID', 0);
        $this->RegisterPropertyBoolean('NotifyFault', true);
        $this->RegisterPropertyInteger('NotifyWindowMinutes', 30);
        $this->RegisterPropertyBoolean('NotifyPause', true);

        $this->RegisterTimer('PresenceTimer', 0, 'HZZ_PresenceCheck($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1); // Kachel "Hausübersicht"

        $this->RegisterAttributeString('DayKey', '');
        $this->RegisterAttributeFloat('DaySum', 0.0);
        $this->RegisterAttributeInteger('DayCount', 0);
        $this->RegisterAttributeString('DailyMeans', '[]');

        $this->RegisterTimer('Midnight', 0, 'HZZ_Midnight($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Tick', 0, 'HZZ_Tick($_IPS[\'TARGET\']);');
        $this->RegisterTimer('ResyncRooms', 0, 'HZZ_ResyncRooms($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Overview', 0, 'HZZ_RoomChanged($_IPS[\'TARGET\']);'); // Hausübersicht jede Minute abgleichen
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        HZHelper::RegisterProfiles();

        $this->RegisterVariableInteger('Hausmodus', 'Hausmodus', 'HZ.Hausmodus', 10);
        $this->EnableAction('Hausmodus');
        $this->RegisterVariableInteger('UrlaubBis', 'Urlaub bis', '~UnixTimestampDate', 20);
        $this->EnableAction('UrlaubBis');
        $this->RegisterVariableBoolean('Feiertag', 'Heute Feiertag', '~Switch', 30);
        $this->RegisterVariableString('FeiertagName', 'Feiertag heute', '', 31);
        $this->RegisterVariableString('NaechsterFeiertag', 'Nächster Feiertag', '', 32);
        $this->RegisterVariableBoolean('Sommerbetrieb', 'Sommerabschaltung aktiv', '~Switch', 40);
        $this->RegisterVariableFloat('AussenMittel', 'Außentemperatur Tagesmittel (gestern)', '~Temperature', 41);
        $this->RegisterVariableInteger('FensterOffen', 'Räume mit offenem Fenster', '', 50);
        $this->RegisterVariableInteger('Overrides', 'Räume im Override', '', 51);
        // Kachel-Design getrennt für PC und Handy (Ident "Design" bleibt für den PC, wie bis 2.2)
        $this->RegisterVariableInteger('Design', 'Design am PC', 'HZ.Design', 12);
        IPS_SetName($this->GetIDForIdent('Design'), 'Design am PC'); // bis 2.2 "Design der Kacheln"
        $this->RegisterVariableInteger('DesignHandy', 'Design am Handy', 'HZ.Design', 13);
        foreach (['Design', 'DesignHandy'] as $ident) {
            $this->EnableAction($ident);
            if (!array_key_exists((int) $this->GetValue($ident), HZHelper::DESIGNS)) {
                $this->SetValue($ident, 0); // Design wurde entfernt
            }
        }
        // Hauptschalter für Push-Nachrichten, auch in der App schaltbar (wirkt nur mit gewählter Visualisierung)
        $isNewPush = @IPS_GetObjectIDByIdent('PushAktiv', $this->InstanceID) === false;
        $this->RegisterVariableBoolean('PushAktiv', 'Push-Nachrichten', '~Switch', 14);
        $this->EnableAction('PushAktiv');
        if ($isNewPush) {
            $this->SetValue('PushAktiv', true);
        }
        $isNew = @IPS_GetObjectIDByIdent('AbwesendNach', $this->InstanceID) === false;
        $this->RegisterVariableInteger('AbwesendNach', 'Abwesend nach', 'HZ.Minuten', 11);
        $this->EnableAction('AbwesendNach');
        if ($isNew) {
            $this->SetValue('AbwesendNach', 30);
        }

        // Anzeige-Schalter der Zentrale aus Version 1.1 bis 1.3 entfernen (Schalter liegen nur noch im Raum)
        foreach (array_keys(HZHelper::SHOW_ITEMS) as $key) {
            if (@IPS_GetObjectIDByIdent('Show_' . $key, $this->InstanceID) !== false) {
                $this->UnregisterVariable('Show_' . $key);
            }
        }

        // Nachrichten neu registrieren
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }
        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        foreach (['PresenceID', 'OutdoorID'] as $prop) {
            $id = $this->ReadPropertyInteger($prop);
            if ($id > 0 && IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
                $this->RegisterReference($id);
            }
        }

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        if (!$this->ReadPropertyBoolean('SummerEnabled') && $this->GetValue('Sommerbetrieb')) {
            $this->SetValue('Sommerbetrieb', false); // Sommerabschaltung abgeschaltet: sofort, nicht erst um Mitternacht
        }
        $this->SetTimerInterval('Tick', 5 * 60 * 1000);
        $this->SetTimerInterval('Overview', 60 * 1000);
        $this->ScheduleMidnight();
        $this->UpdateHoliday();
        $this->SetStatus(102);
        // Zentrale ist (wieder) da: alle Räume rechnen neu und senden ihren Sollwert fest.
        // Nicht hier direkt, sondern kurz danach per Timer: Während ApplyChanges (z. B. beim Anlegen)
        // ist die Instanz für Aufrufe von außen noch nicht bereit, die Räume fragen aber HZZ_GetSettings ab.
        $this->SetTimerInterval('ResyncRooms', 3000);
    }

    /** Alle Räume neu rechnen und fest senden lassen (einmalig nach Start/Übernehmen). */
    public function ResyncRooms()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $this->SetTimerInterval('ResyncRooms', 0);
        // Räume, die gerade noch laden, werden übersprungen: Sie rechnen und senden beim eigenen Start ohnehin selbst
        $rooms = $this->GetRooms();
        foreach ($rooms as $i => $room) {
            if (IPS_GetInstance($room)['InstanceStatus'] !== 102) {
                continue; // Raum nicht aktiv (lädt, inaktiv oder fehlerhaft konfiguriert)
            }
            if ($i > 0) {
                IPS_Sleep(1500); // gestaffelt senden, nicht alle Räume gleichzeitig (Duty Cycle)
            }
            try {
                @HZR_Resync($room);
            } catch (\Throwable $e) {
                $this->LogMessage('Raum ' . $room . ' konnte nicht neu gerechnet werden: ' . $e->getMessage(), KL_WARNING);
            }
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELMESSAGE && $Data[0] === KR_READY) {
            $this->ApplyChanges();
            return;
        }
        if ($Message === VM_UPDATE && $SenderID === $this->ReadPropertyInteger('PresenceID') && $Data[1]) {
            if ((bool) $Data[0]) {
                // jemand ist zurück: sofort
                $this->SetTimerInterval('PresenceTimer', 0);
                $this->NotifyRooms();
            } else {
                // niemand da: erst nach der eingestellten Zeit Abwesend
                $this->SetTimerInterval('PresenceTimer', ((int) $this->GetValue('AbwesendNach') * 60 + 5) * 1000);
                $this->NotifyRooms();
            }
            $this->UpdateOverview();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Hausmodus':
                $this->SetValue('Hausmodus', (int) $Value);
                if ((int) $Value !== HZHelper::HOUSE_URLAUB) {
                    $this->SetValue('UrlaubBis', 0);
                }
                $this->NotifyRooms();
                break;
            case 'UrlaubBis':
                $this->SetValue('UrlaubBis', (int) $Value);
                if ((int) $Value > time()) {
                    $this->SetValue('Hausmodus', HZHelper::HOUSE_URLAUB);
                }
                $this->NotifyRooms();
                break;
            case 'Design':
            case 'DesignHandy':
                if (!array_key_exists((int) $Value, HZHelper::DESIGNS)) { // unbekannte Werte ignorieren
                    break;
                }
                $this->SetValue($Ident, (int) $Value);
                $this->NotifyRooms(); // Räume zeichnen ihre Kachel neu, die Übersicht auch
                break;
            case 'PushAktiv':
                $this->SetValue('PushAktiv', (bool) $Value);
                $this->NotifyRooms();
                break;
            case 'AbwesendNach':
                $this->SetValue('AbwesendNach', max(0, (int) $Value));
                $this->NotifyRooms();
                break;
            default:
                throw new Exception('Unbekannter Ident: ' . $Ident);
        }
    }

    /** Täglich kurz nach Mitternacht. */
    public function Midnight()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        // Tagesmittel nur einmal je Tag abschließen: Lief der 5-min-Takt schon nach Mitternacht, hat er das erledigt
        // (sonst würde der neue Tag mit nur einem Messwert als eigener Tag gezählt)
        $today = date('Y-m-d');
        if ($this->ReadAttributeString('DayKey') !== $today) {
            $this->CloseDay();
            $this->WriteAttributeString('DayKey', $today);
        }
        $this->UpdateHoliday();
        $this->ScheduleMidnight();
        $this->NotifyRooms();
    }

    /** Alle 5 Minuten: Außentemperatur sammeln, Urlaubsende prüfen, Zusammenfassung. */
    public function Tick()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $outdoor = $this->ReadPropertyInteger('OutdoorID');
        if ($outdoor > 0 && IPS_VariableExists($outdoor)) {
            $today = date('Y-m-d');
            if ($this->ReadAttributeString('DayKey') !== $today) {
                $this->CloseDay();
                $this->WriteAttributeString('DayKey', $today);
            }
            $this->WriteAttributeFloat('DaySum', $this->ReadAttributeFloat('DaySum') + (float) GetValue($outdoor));
            $this->WriteAttributeInteger('DayCount', $this->ReadAttributeInteger('DayCount') + 1);
        }

        if ($this->GetValue('Hausmodus') === HZHelper::HOUSE_URLAUB) {
            $until = (int) $this->GetValue('UrlaubBis');
            $preheat = $this->ReadPropertyInteger('VacationPreheatHours') * 3600;
            if ($until > 0 && time() >= $until - $preheat) {
                $this->SetValue('Hausmodus', HZHelper::HOUSE_AUTO);
                $this->SetValue('UrlaubBis', 0);
                $this->LogMessage('Urlaub beendet, Räume zurück im Automatikbetrieb', KL_NOTIFY);
                $this->NotifyRooms();
            }
        }

        $windows = 0;
        $overrides = 0;
        $this->freshStates = true;
        foreach ($this->GetRooms() as $room) {
            $state = $this->RoomState($room);
            if (!is_array($state)) {
                continue;
            }
            $windows += !empty($state['window']) ? 1 : 0;
            $overrides += !empty($state['override']) ? 1 : 0;
        }
        $this->freshStates = false;
        $this->SetValue('FensterOffen', $windows);
        $this->SetValue('Overrides', $overrides);
        $this->UpdateOverview(); // nutzt die eben abgefragten Zustände
    }

    /** Einstellungen für die Raum-Instanzen als JSON. */
    public function GetSettings(): string
    {
        $house = (int) $this->GetValue('Hausmodus');
        $effective = $house;
        $summer = $this->ReadPropertyBoolean('SummerEnabled') && $this->GetValue('Sommerbetrieb');
        if ($summer) {
            $effective = HZHelper::HOUSE_AUS;
        } elseif ($house === HZHelper::HOUSE_AUTO && $this->ReadPropertyBoolean('PresenceAutoAway')) {
            $presence = $this->ReadPropertyInteger('PresenceID');
            if ($presence > 0 && IPS_VariableExists($presence) && !GetValue($presence)
                && time() - (int) IPS_GetVariable($presence)['VariableChanged'] >= (int) $this->GetValue('AbwesendNach') * 60) {
                $effective = HZHelper::HOUSE_ABWESEND;
            }
        }
        return json_encode([
            'houseMode'       => $effective,
            'houseModeSet'    => $house,
            'summer'          => $summer,
            'presenceAway'    => $effective === HZHelper::HOUSE_ABWESEND && $house === HZHelper::HOUSE_AUTO,
            'boostMinutes'    => $this->ReadPropertyInteger('BoostMinutes'),
            'overrideMode'    => $this->ReadPropertyInteger('OverrideMode'),
            'overrideMinutes' => $this->ReadPropertyInteger('OverrideMinutes'),
            'windowOpen'      => $this->ReadPropertyInteger('WindowDelayOpen'),
            'windowClose'     => $this->ReadPropertyInteger('WindowDelayClose'),
            'minTemp'         => $this->ReadPropertyFloat('MinTemp'),
            'defaults'        => $this->GetDefaultTemps(),
            'nextHoliday'     => $this->GetValue('NaechsterFeiertag'),
            'bundesland'      => $this->ReadPropertyString('Bundesland'),
            'extraHolidays'   => $this->GetExtraHolidays(),
            'vacationUntil'   => (int) $this->GetValue('UrlaubBis'),
            'preheatHours'    => $this->ReadPropertyInteger('VacationPreheatHours'),
            'dutyCycle'       => $this->ReadDutyCycle(),
            'dutyCycleLimit'  => $this->ReadPropertyInteger('DutyCycleLimit'),
            'deviceTimeout'   => $this->ReadPropertyInteger('DeviceTimeoutMinutes'),
            'design'          => (int) $this->GetValue('Design'),
            'designMobile'    => (int) $this->GetValue('DesignHandy'),
            'notify'          => [
                'on'     => $this->NotifyTarget() > 0 && (bool) $this->GetValue('PushAktiv'),
                'fault'  => $this->ReadPropertyBoolean('NotifyFault'),
                'window' => $this->ReadPropertyInteger('NotifyWindowMinutes'),
                'pause'  => $this->ReadPropertyBoolean('NotifyPause'),
            ],
        ]);
    }

    // ------------------------------------------------------------------ Push-Nachrichten

    /** Gewählte Visualisierung für Push-Nachrichten oder 0 (= aus). */
    private function NotifyTarget(): int
    {
        $id = $this->ReadPropertyInteger('NotifyVisuID');
        return ($id > 0 && IPS_InstanceExists($id)) ? $id : 0;
    }

    /**
     * Push-Nachricht an alle Geräte der gewählten Visualisierung (Kachel-Visualisierung oder WebFront).
     * Wird von den Räumen aufgerufen; Antippen öffnet den Raum (falls er in der Visualisierung liegt).
     */
    public function Notify(int $RoomID, string $Text): bool
    {
        $visu = $this->NotifyTarget();
        if ($visu === 0 || ($RoomID > 0 && !$this->GetValue('PushAktiv'))) {
            return false; // keine Visualisierung gewählt oder per Schalter „Push-Nachrichten“ aus (Testnachricht geht immer)
        }
        $title = $RoomID > 0 && IPS_ObjectExists($RoomID) ? IPS_GetName($RoomID) : 'Heizung';
        $title = mb_substr($title, 0, 32);
        $text = mb_substr($Text, 0, 256);
        $target = $RoomID > 0 ? $RoomID : $this->InstanceID;
        $module = (string) (IPS_GetInstance($visu)['ModuleInfo']['ModuleName'] ?? '');
        try {
            if (stripos($module, 'WebFront') !== false && function_exists('WFC_PushNotification')) {
                $ok = @WFC_PushNotification($visu, $title, $text, '', $target);
                if ($ok === false && $target !== 0) {
                    $ok = @WFC_PushNotification($visu, $title, $text, '', 0);
                }
            } elseif (function_exists('VISU_PostNotification')) {
                $ok = @VISU_PostNotification($visu, $title, $text, 'Warning', $target);
                if ($ok === false && $target !== 0) {
                    // Ziel muss in der Visualisierung liegen. Liegt der Raum dort nicht: ohne Ziel senden
                    $ok = @VISU_PostNotification($visu, $title, $text, 'Warning', 0);
                }
            } else {
                $ok = false;
            }
        } catch (\Throwable $e) {
            $ok = false;
        }
        if ($ok === false) {
            $this->LogMessage('Push-Nachricht konnte nicht gesendet werden (' . $title . ': ' . $text . ')', KL_WARNING);
            return false;
        }
        $this->SendDebug('Push', $title . ': ' . $text, 0);
        return true;
    }

    /** Button im Formular. */
    public function SendTestNotification()
    {
        if ($this->NotifyTarget() === 0) {
            echo 'Bitte zuerst unter „Push-Nachrichten“ eine Visualisierung wählen und übernehmen.';
            return;
        }
        echo $this->Notify(0, 'Testnachricht der Heizungssteuerung') ? 'Testnachricht gesendet.' : 'Senden fehlgeschlagen, siehe Meldungen.';
    }

    /** Name des Feiertags am Tag des Zeitstempels, sonst ''. */
    public function GetHolidayName(int $Timestamp): string
    {
        $year = (int) date('Y', $Timestamp);
        $list = HZHelper::Holidays($year, $this->ReadPropertyString('Bundesland'), $this->GetExtraHolidays());
        return $list[date('Y-m-d', $Timestamp)] ?? '';
    }

    /** Überträgt die Standardtemperaturen auf alle Räume (überschreibt deren Werte). */
    public function ApplyDefaultsToRooms()
    {
        $json = json_encode($this->GetDefaultTemps());
        foreach ($this->GetRooms() as $room) {
            HZR_SetModeTemperatures($room, $json);
        }
        echo 'Standardtemperaturen auf ' . count($this->GetRooms()) . ' Räume übertragen.';
    }

    /** Feiertag neu prüfen (Button im Konfigurationsformular). */
    public function RefreshHoliday()
    {
        $this->UpdateHoliday();
        $this->NotifyRooms();
        echo 'Heute: ' . ($this->GetValue('FeiertagName') ?: 'kein Feiertag') . ' · Nächster: ' . $this->GetValue('NaechsterFeiertag');
    }

    public function NotifyRooms()
    {
        foreach ($this->GetRooms() as $room) {
            try {
                @HZR_Update($room);
            } catch (\Throwable $e) {
            }
        }
        $this->UpdateOverview();
    }

    /** Verzögerung "Abwesend nach" ist abgelaufen. */
    public function PresenceCheck()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $this->SetTimerInterval('PresenceTimer', 0);
        $this->NotifyRooms();
    }

    // ------------------------------------------------------------------ Hausübersicht (Kachel)

    /** Wird von den Räumen aufgerufen, wenn sich ihre Kurzinfo ändert. */
    public function RoomChanged()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $this->freshStates = true; // Abgleich jede Minute: alle Räume frisch abfragen
        $this->UpdateOverview();
        $this->freshStates = false;
    }

    /** Ein Raum meldet seinen neuen Zustand gleich mit (er selbst ist während dieses Aufrufs beschäftigt). */
    public function RoomStateChanged(int $RoomID, string $State)
    {
        $this->callerRoom = $RoomID;
        $this->callerState = $State;
        $this->UpdateOverview();
        $this->callerRoom = 0;
    }

    private $callerRoom = 0;
    private $callerState = '';
    private $freshStates = false; // false: andere Räume aus dem Zwischenspeicher (sie melden Änderungen selbst)

    /** Zustand eines Raums: vom meldenden Raum direkt, sonst frisch abgefragt, notfalls der zuletzt bekannte. */
    private function RoomState(int $room): ?array
    {
        $cache = json_decode((string) $this->GetBuffer('RoomStates'), true);
        $cache = is_array($cache) ? $cache : [];
        $json = '';
        if ($room === $this->callerRoom) {
            $json = $this->callerState;
        } elseif (!$this->freshStates && isset($cache[(string) $room])) {
            return $cache[(string) $room]; // bekannt: nicht bei jeder Meldung eines Raums alle anderen abfragen
        } else {
            try {
                $json = (string) @HZR_GetState($room); // Raum lädt gerade o. Ä.: dann den zuletzt bekannten Zustand nehmen
            } catch (\Throwable $e) {
                $json = '';
            }
        }
        $state = json_decode($json, true);
        if (is_array($state)) {
            $cache[(string) $room] = $state;
            $this->SetBuffer('RoomStates', json_encode($cache));
            return $state;
        }
        return $cache[(string) $room] ?? null;
    }

    public function GetVisualizationTile()
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        return $html . '<script>handleMessage(' . json_encode(json_encode($this->BuildOverview())) . ');</script>';
    }

    private function UpdateOverview(): void
    {
        $json = json_encode($this->BuildOverview());
        if ($json === $this->GetBuffer('LastTile')) {
            return; // unverändert: nichts an die Kacheln senden
        }
        $this->SetBuffer('LastTile', $json);
        $this->UpdateVisualizationValue($json);
    }

    private function BuildOverview(): array
    {
        $rooms = [];
        $windows = 0;
        $faults = 0;
        foreach ($this->GetRooms() as $room) {
            $state = $this->RoomState($room);
            if (!is_array($state)) {
                continue;
            }
            $windows += !empty($state['window']) ? 1 : 0;
            $faults += !empty($state['fault']) ? 1 : 0;
            $rooms[] = [
                'id'     => $room,
                'name'   => (string) ($state['name'] ?? IPS_GetName($room)),
                'ist'    => (float) ($state['ist'] ?? 0),
                'soll'   => (float) ($state['soll'] ?? 0),
                'mode'   => (int) ($state['mode'] ?? 0),
                'reason' => (string) ($state['reason'] ?? ''),
                'window' => !empty($state['window']),
                'fault'  => (string) ($state['fault'] ?? ''),
                'today'  => $state['today'] ?? [],
                'humidity' => isset($state['humidity']) ? (float) $state['humidity'] : null,
                'valve'  => (string) ($state['valve'] ?? ''),
                'op'     => (int) ($state['op'] ?? 0),
                'next'   => (string) ($state['next'] ?? ''),
                'windowSince' => (string) ($state['windowSince'] ?? ''),
            ];
        }
        usort($rooms, function ($a, $b) {
            return strnatcasecmp($a['name'], $b['name']);
        });
        $settings = json_decode($this->GetSettings(), true);
        $houseNames = ['Auto', 'Abwesend', 'Urlaub', 'Aus'];
        $house = (int) $this->GetValue('Hausmodus');
        $presence = $this->ReadPropertyInteger('PresenceID');
        $presenceText = ($presence > 0 && IPS_VariableExists($presence)) ? (GetValue($presence) ? 'Anwesend' : 'Niemand da') : '';
        return [
            'name'        => IPS_GetName($this->InstanceID),
            'house'       => $houseNames[$house] ?? 'Auto',
            'presence'    => $presenceText,
            'summer'      => (bool) $settings['summer'],
            'nextHoliday' => (string) $this->GetValue('NaechsterFeiertag'),
            'windows'     => $windows,
            'faults'      => $faults,
            'rooms'       => $rooms,
            'modes'       => HZHelper::MODE_NAMES,
            'colors'      => array_map(function ($c) {
                return sprintf('#%06X', $c);
            }, HZHelper::MODE_COLORS),
            'effective'   => $houseNames[(int) $settings['houseMode']] ?? 'Auto',
            'design'      => array_key_exists((int) $this->GetValue('Design'), HZHelper::DESIGNS) ? (int) $this->GetValue('Design') : 0,
            'designMobile' => array_key_exists((int) $this->GetValue('DesignHandy'), HZHelper::DESIGNS) ? (int) $this->GetValue('DesignHandy') : 0,
        ];
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $options = [];
        foreach (HZHelper::STATES as $code => $name) {
            $options[] = ['caption' => $name, 'value' => $code];
        }
        foreach ($form['elements'] as &$element) {
            if (($element['type'] ?? '') === 'ExpansionPanel') {
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'Bundesland') {
                        $item['options'] = $options;
                    }
                }
            }
        }
        return json_encode($form);
    }

    private function GetDefaultTemps(): array
    {
        return [
            1 => $this->ReadPropertyFloat('DefFrost'),
            2 => $this->ReadPropertyFloat('DefAbwesend'),
            3 => $this->ReadPropertyFloat('DefEco'),
            4 => $this->ReadPropertyFloat('DefNacht'),
            5 => $this->ReadPropertyFloat('DefKomfort'),
        ];
    }

    private function ReadDutyCycle(): float
    {
        $id = $this->ReadPropertyInteger('DutyCycleID');
        return ($id > 0 && IPS_VariableExists($id)) ? (float) GetValue($id) : -1.0;
    }

    private function GetExtraHolidays(): array
    {
        $list = json_decode((string) $this->ReadPropertyString('ExtraHolidays'), true);
        return is_array($list) ? $list : [];
    }

    private function GetRooms(): array
    {
        $rooms = [];
        foreach (IPS_GetInstanceListByModuleID(self::ROOM_GUID) as $id) {
            // Während ein Raum (neu) geladen wird, z. B. nach einem Modul-Update oder Neustart,
            // gibt es seine Eigenschaften noch nicht ("InstanceInterface is not available"): dann überspringen
            $central = @IPS_GetProperty($id, 'CentralID');
            if ($central === false || $central === null) {
                continue;
            }
            $central = (int) $central;
            if ($central === $this->InstanceID || $central === 0) {
                $rooms[] = $id;
            }
        }
        return $rooms;
    }

    private function UpdateHoliday(): void
    {
        $name = $this->GetHolidayName(time());
        $this->SetValue('Feiertag', $name !== '');
        $this->SetValue('FeiertagName', $name);

        $next = '';
        for ($d = 1; $d <= 400 && $next === ''; $d++) {
            $ts = strtotime('+' . $d . ' days', mktime(12, 0, 0));
            $n = $this->GetHolidayName($ts);
            if ($n !== '') {
                $days = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
                $next = $days[(int) date('N', $ts)] . ' ' . date('d.m.', $ts) . ' · ' . $n;
            }
        }
        $this->SetValue('NaechsterFeiertag', $next);
    }

    private function ScheduleMidnight(): void
    {
        $next = mktime(0, 0, 5, (int) date('n'), (int) date('j') + 1);
        $this->SetTimerInterval('Midnight', max(1, $next - time()) * 1000);
    }

    /** Schließt den Tagesmittelwert ab und bewertet die Sommerabschaltung. */
    private function CloseDay(): void
    {
        $count = $this->ReadAttributeInteger('DayCount');
        if ($count > 0) {
            $mean = $this->ReadAttributeFloat('DaySum') / $count;
            $means = json_decode((string) $this->ReadAttributeString('DailyMeans'), true) ?: [];
            $means[] = round($mean, 1);
            $means = array_slice($means, -14);
            $this->WriteAttributeString('DailyMeans', json_encode($means));
            $this->SetValue('AussenMittel', round($mean, 1));
        }
        $this->WriteAttributeFloat('DaySum', 0.0);
        $this->WriteAttributeInteger('DayCount', 0);

        if (!$this->ReadPropertyBoolean('SummerEnabled')) {
            if ($this->GetValue('Sommerbetrieb')) {
                $this->SetValue('Sommerbetrieb', false);
            }
            return;
        }
        $means = json_decode((string) $this->ReadAttributeString('DailyMeans'), true) ?: [];
        $days = max(1, $this->ReadPropertyInteger('SummerDays'));
        $threshold = $this->ReadPropertyFloat('SummerThreshold');
        if (count($means) < $days) {
            return;
        }
        $recent = array_slice($means, -$days);
        $summer = (bool) $this->GetValue('Sommerbetrieb');
        if (!$summer && min($recent) >= $threshold) {
            $this->SetValue('Sommerbetrieb', true);
            $this->LogMessage('Sommerabschaltung aktiviert', KL_NOTIFY);
        } elseif ($summer && end($means) < $threshold - 1.0) {
            $this->SetValue('Sommerbetrieb', false);
            $this->LogMessage('Sommerabschaltung beendet', KL_NOTIFY);
        }
    }

    /**
     * Ist die Instanz geladen? Nach einem Modul-Update oder beim Neustart lädt Symcon die Instanzen neu; ein Timer,
     * der genau dann fällt, fände Eigenschaften und Puffer noch nicht („InstanceInterface is not available“).
     * Dann diesen Durchlauf auslassen, der nächste kommt gleich.
     */
    private function IsLoaded(): bool
    {
        $p = @IPS_GetProperty($this->InstanceID, 'Bundesland');
        return $p !== false && $p !== null;
    }
}
