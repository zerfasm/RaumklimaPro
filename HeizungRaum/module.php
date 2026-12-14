<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/HeizungHelper.php';

class HeizungRaum extends IPSModule
{
    private const CENTRAL_GUID = '{6BBDBD04-0099-4FFB-BFC8-80DFAC38E260}';

    private const DAY_SHORT = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];

    // ------------------------------------------------------------------ Lebenszyklus

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('CentralID', 0);
        $this->RegisterPropertyInteger('HMInstanceID', 0);   // klassisches Homematic: Kanal des Wandthermostats
        $this->RegisterPropertyBoolean('HMUseWindow', true);
        $this->RegisterPropertyInteger('TempID', 0);
        $this->RegisterPropertyInteger('HumidityID', 0);
        $this->RegisterPropertyString('SetpointTargets', '[]');
        $this->RegisterPropertyInteger('SetpointFeedbackID', 0);
        $this->RegisterPropertyString('Valves', '[]');
        $this->RegisterPropertyString('Windows', '[]');
        $this->RegisterPropertyBoolean('TiltedAsOpen', true);
        $this->RegisterPropertyInteger('PresenceID', 0);
        $this->RegisterPropertyInteger('PresenceMinutes', 30);
        $this->RegisterPropertyFloat('BoostSetpoint', 30.0);
        $this->RegisterPropertyInteger('BoostSwitchID', 0);
        $this->RegisterPropertyFloat('OffSetpoint', 5.0);
        $this->RegisterPropertyInteger('ValveStaleHours', 0);

        $this->RegisterAttributeFloat('LastWritten', -1.0);
        $this->RegisterAttributeFloat('PrevWritten', -1.0);
        $this->RegisterAttributeInteger('LastWriteTime', 0);
        $this->RegisterAttributeInteger('BoostUntil', 0);
        $this->RegisterAttributeFloat('OverrideTemp', 0.0);
        $this->RegisterAttributeInteger('WindowSince', 0);
        $this->RegisterAttributeInteger('LastMotion', 0);
        $this->RegisterAttributeBoolean('Initialized', false);
        $this->RegisterAttributeString('CentralCache', '');
        $this->RegisterAttributeBoolean('CentralLost', false);
        $this->RegisterAttributeBoolean('ForceWrite', true);
        $this->RegisterAttributeInteger('StartTime', 0);
        $this->RegisterAttributeInteger('LastSync', 0);
        $this->RegisterAttributeInteger('BoostStart', 0);
        $this->RegisterAttributeString('Log', '[]');
        $this->RegisterAttributeBoolean('DeviceBoostSeen', false);
        $this->RegisterAttributeInteger('LastSendTime', 0);
        $this->RegisterAttributeString('SendLog', '[]');
        $this->RegisterAttributeString('OverviewHash', '');
        $this->RegisterAttributeBoolean('DesignSplit25', false); // Umstellung auf Design je Gerät (2.5) erledigt
        $this->RegisterPropertyBoolean('TileDebug', false);     // Diagnose-Overlay in der Kachel
        // Verlauf im Archiv aufzeichnen, je Wert einzeln (aus = Aufzeichnung beenden, bisherige Daten bleiben)
        $this->RegisterPropertyBoolean('ArchiveIst', true);
        $this->RegisterPropertyBoolean('ArchiveSoll', true);
        $this->RegisterPropertyBoolean('ArchiveFeuchte', true);
        // Push-Nachrichten: zuletzt gemeldeter Zustand, damit jede Meldung nur einmal kommt
        $this->RegisterAttributeString('NotifiedFault', 'OK');
        $this->RegisterAttributeBoolean('NotifiedWindow', false);
        $this->RegisterAttributeString('NotifiedPause', '');
        $this->RegisterAttributeInteger('WindowRawTime', 0);      // letzter Wechsel am Fensterkontakt (vor der Verzögerung)
        $this->RegisterAttributeInteger('DeviceOverrideTime', 0); // wann zuletzt ein Drehen am Gerät als Override erkannt wurde

        $this->RegisterTimer('Tick', 0, 'HZR_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('WindowTimer', 0, 'HZR_WindowTimer($_IPS[\'TARGET\']);');
        $this->RegisterTimer('BoostTimer', 0, 'HZR_EndBoost($_IPS[\'TARGET\']);');
        $this->RegisterTimer('PlanChanged', 0, 'HZR_PlanChanged($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        HZHelper::RegisterProfiles();

        $this->RegisterVariableInteger('Betriebsart', 'Betriebsart', 'HZ.Betriebsart', 10);
        $this->EnableAction('Betriebsart');
        // Sichtbar ist nur "Status" (Modus + Grund in einer Zeile). Modus und Grund bleiben für Skripte und Archiv, ausgeblendet.
        $this->RegisterVariableString('Status', 'Status', '', 12);
        $this->RegisterVariableInteger('AktiverModus', 'Aktiver Modus', 'HZ.Heizmodus', 90);
        $this->RegisterVariableString('Grund', 'Grund', '', 91);
        foreach (['AktiverModus', 'Grund'] as $ident) {
            $id = $this->GetIDForIdent($ident);
            IPS_SetPosition($id, $ident === 'AktiverModus' ? 90 : 91);
            if (!IPS_GetObject($id)['ObjectIsHidden']) {
                IPS_SetHidden($id, true);
            }
        }
        $this->RegisterVariableFloat('Ist', 'Ist-Temperatur', '~Temperature', 20);
        $this->RegisterVariableFloat('Luftfeuchte', 'Luftfeuchte', '~Humidity.F', 24);
        $this->RegisterVariableFloat('Soll', 'Solltemperatur', 'HZ.Temperatur', 21);
        $this->EnableAction('Soll');
        // Ab 1.7 Text, damit mehrere Stellantriebe hintereinander erscheinen ("3 % / 20 % / 15 %")
        $oldValve = @IPS_GetObjectIDByIdent('Ventil', $this->InstanceID);
        if ($oldValve !== false && IPS_GetVariable($oldValve)['VariableType'] !== 3) {
            $this->UnregisterVariable('Ventil');
        }
        $this->RegisterVariableString('Ventil', 'Ventilposition', '', 22);
        $this->RegisterVariableBoolean('Fenster', 'Fenster offen', '~Window', 23);
        $this->RegisterVariableBoolean('Boost', 'Boost', '~Switch', 30);
        $this->EnableAction('Boost');
        $this->RegisterVariableInteger('OverrideBis', 'Override aktiv bis', '~UnixTimestamp', 31);
        $this->RegisterVariableBoolean('FeiertagWieSonntag', 'Feiertag wie Sonntag', '~Switch', 40);
        $isNewDesign = @IPS_GetObjectIDByIdent('Design', $this->InstanceID) === false;
        $isNewDesignHandy = @IPS_GetObjectIDByIdent('DesignHandy', $this->InstanceID) === false;
        $this->RegisterVariableInteger('Design', 'Design am PC', 'HZ.DesignRaum', 49);
        IPS_SetName($this->GetIDForIdent('Design'), 'Design am PC'); // bis 2.4 "Design der Kachel" (galt für beide Geräte)
        $this->RegisterVariableInteger('DesignHandy', 'Design am Handy', 'HZ.DesignRaum', 50);
        $this->EnableAction('Design');
        $this->EnableAction('DesignHandy');
        if (!$this->ReadAttributeBoolean('DesignSplit25')) {
            // 2.5: Ein bis 2.4 fest gewähltes Raum-Design überstimmte die Zentrale auf beiden Geräten.
            // Beide wieder auf "wie Zentrale", damit "Design am PC/Handy" der Zentrale sofort wirkt.
            $this->SetValue('Design', -1);
            $this->SetValue('DesignHandy', -1);
            $this->WriteAttributeBoolean('DesignSplit25', true);
        }
        foreach (['Design', 'DesignHandy'] as $ident) {
            $v = (int) $this->GetValue($ident);
            if (($ident === 'Design' ? $isNewDesign : $isNewDesignHandy) || ($v !== -1 && !array_key_exists($v, HZHelper::DESIGNS))) {
                $this->SetValue($ident, -1); // wie Zentrale (neu oder Design wurde entfernt)
            }
        }
        $this->EnableAction('FeiertagWieSonntag');
        $this->RegisterVariableString('NaechsteSchaltungen', 'Nächste Schaltung', '', 13);
        $nextID = $this->GetIDForIdent('NaechsteSchaltungen');
        IPS_SetPosition($nextID, 13); // direkt unter Status, vor den Wochenplänen
        if (IPS_GetName($nextID) === 'Nächste Schaltungen') {
            IPS_SetName($nextID, 'Nächste Schaltung'); // Name aus 1.6 und älter angleichen
        }
        // Ab 1.9 Text: "OK" oder welches Gerät nicht erreichbar ist
        $oldFault = @IPS_GetObjectIDByIdent('Stoerung', $this->InstanceID);
        if ($oldFault !== false && IPS_GetVariable($oldFault)['VariableType'] !== 3) {
            $this->UnregisterVariable('Stoerung');
        }
        $this->RegisterVariableString('Stoerung', 'Störung', '', 42);
        if ((string) $this->GetValue('Stoerung') === '') {
            $this->SetValue('Stoerung', 'OK');
        }
        $this->RegisterVariableString('Funkpause', 'Funkpause', '', 44);
        $isNewPush = @IPS_GetObjectIDByIdent('PushAktiv', $this->InstanceID) === false;
        $this->RegisterVariableBoolean('PushAktiv', 'Push-Nachrichten für diesen Raum', '~Switch', 48);
        $this->EnableAction('PushAktiv');
        if ($isNewPush) {
            $this->SetValue('PushAktiv', true);
        }
        $this->RegisterVariableString('Protokoll', 'Schaltprotokoll', '~HTMLBox', 43);

        $pos = 50;
        foreach (HZHelper::TEMP_IDENTS as $mode => $ident) {
            $this->RegisterVariableFloat($ident, 'Temperatur ' . HZHelper::MODE_NAMES[$mode], 'HZ.Temperatur', $pos++);
            $this->EnableAction($ident);
        }
        $pos = 60;
        foreach (HZHelper::SHOW_ITEMS as $key => $label) {
            $ident = 'Anzeige_' . $key;
            $show = !in_array($key, ['Override', 'Protokoll'], true); // Override steht im Status, Protokoll bei Bedarf: ab Werk ausgeblendet
            // Version 1.0: Boolean "Show_…" im Raum, übernehmen und entfernen
            if (@IPS_GetObjectIDByIdent('Show_' . $key, $this->InstanceID) !== false) {
                $show = (bool) $this->GetValue('Show_' . $key);
                $this->UnregisterVariable('Show_' . $key);
            }
            // Version 1.1 bis 1.3: Integer "wie Zentrale / an / aus", in an/aus umwandeln (aus bleibt aus)
            $old = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            $isNew = $old === false;
            if (!$isNew && IPS_GetVariable($old)['VariableType'] !== 0) {
                $show = (int) $this->GetValue($ident) !== 2;
                $this->UnregisterVariable($ident);
                $isNew = true;
            }
            $this->RegisterVariableBoolean($ident, $label . ' anzeigen', '~Switch', $pos++);
            if ($ident === 'Anzeige_Next' && IPS_GetName($this->GetIDForIdent($ident)) === 'Nächste Schaltungen anzeigen') {
                IPS_SetName($this->GetIDForIdent($ident), 'Nächste Schaltung anzeigen');
            }
            $this->EnableAction($ident);
            if ($isNew) {
                $this->SetValue($ident, $show);
            }
        }

        if (!$this->ReadAttributeBoolean('Initialized')) {
            $defaults = $this->GetSettings()['defaults'];
            foreach (HZHelper::TEMP_IDENTS as $mode => $ident) {
                $this->SetValue($ident, (float) ($defaults[$mode] ?? HZHelper::DEFAULT_TEMPS[$mode]));
            }
            $this->WriteAttributeBoolean('Initialized', true);
        }

        $this->EnsureSchedules(false);

        // Nachrichten und Referenzen neu aufbauen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }
        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        foreach ($this->GetWatchedVariables() as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
            $this->RegisterReference($id);
        }
        foreach ($this->GetSetpointTargets() as $id) {
            $this->RegisterReference($id);
        }
        $this->RegisterPlanMessages();

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        if ($this->ReadPropertyInteger('HMInstanceID') > 0 && $this->HMVar('SET_TEMPERATURE') === 0) {
            $this->SetStatusSafe(201); // Homematic-Instanz ohne SET_TEMPERATURE: falscher Kanal
        } elseif (count($this->GetSetpointTargetsChecked()[1]) > 0 || $this->IsReadonlyBoostSwitch()) {
            $this->SetStatusSafe(202); // Homematic-Thermostat- oder nur lesbare Variable als Ziel: wird nie beschrieben
        } elseif ($this->GetTempID() === 0 || (count($this->GetSetpointTargets()) === 0 && $this->HMID() === 0)) {
            $this->SetStatus(104); // inaktiv: Pflichtfelder fehlen
        } else {
            $this->SetStatus(102);
        }

        $this->EnsureArchive();

        // Wiederanlauf: Sollwert nach jedem Start einmal fest senden, Schonfrist für Rückmeldungen
        $this->WriteAttributeBoolean('ForceWrite', true);
        $this->WriteAttributeInteger('StartTime', time());

        $this->ReadSensors();
        $window = $this->ReadWindowRaw();
        if ($window !== (bool) $this->GetValue('Fenster')) {
            $this->ApplyWindow($window);
        }
        $this->SetTimerInterval('Tick', 60 * 1000);
        $this->applying = true; // eigener Start: immer rechnen und senden (Wiederanlauf), ohne Ladeprüfung
        $this->Update();
        $this->applying = false;
    }

    private $applying = false;

    /** Nachrichten eines Wochenplans, nach denen neu gerechnet wird (Aktionsnamen bewusst nicht, die setzt das Modul selbst). */
    private const PLAN_MESSAGES = [
        'EM_CHANGEACTIVE', 'EM_ADDSCHEDULEGROUP', 'EM_REMOVESCHEDULEGROUP', 'EM_CHANGESCHEDULEGROUP',
        'EM_ADDSCHEDULEGROUPPOINT', 'EM_REMOVESCHEDULEGROUPPOINT', 'EM_CHANGESCHEDULEGROUPPOINT',
    ];

    /** Änderungen an den Wochenplänen sofort übernehmen (Status, nächste Schaltung, Hausübersicht). */
    private function RegisterPlanMessages(): void
    {
        foreach (['PlanNormal', 'PlanFeiertag'] as $planIdent) {
            $planID = @IPS_GetObjectIDByIdent($planIdent, $this->InstanceID);
            if ($planID === false) {
                continue;
            }
            foreach (self::PLAN_MESSAGES as $const) {
                if (defined($const)) {
                    $this->RegisterMessage($planID, constant($const));
                }
            }
        }
    }

    /** Wochenplan wurde bearbeitet: kurz warten (mehrere Änderungen auf einmal), dann neu rechnen. */
    public function PlanChanged()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $this->SetTimerInterval('PlanChanged', 0);
        $this->Update();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        $this->settingsMemo = null;
        if ($Message === IPS_KERNELMESSAGE && $Data[0] === KR_READY) {
            $this->ApplyChanges();
            return;
        }
        foreach (self::PLAN_MESSAGES as $const) {
            if (defined($const) && $Message === constant($const)) {
                $this->SetTimerInterval('PlanChanged', 2000);
                return;
            }
        }
        if ($Message !== VM_UPDATE) {
            return;
        }

        if (in_array($SenderID, $this->GetWindowIDs(), true)) {
            $this->OnWindowChange();
            return;
        }
        if ($SenderID === $this->GetFeedbackID() && $Data[1]) {
            $this->OnSetpointFeedback((float) $Data[0]);
        }
        if ($SenderID === $this->ReadPropertyInteger('PresenceID') && $Data[0]) {
            $this->WriteAttributeInteger('LastMotion', time());
            if ($this->GetValue('AktiverModus') === HZHelper::MODE_ECO) {
                $this->Update();
            }
            return;
        }
        if ($this->HMID() > 0 && in_array($SenderID, [$this->HMVar('CONTROL_MODE'), $this->HMVar('BOOST_STATE')], true)) {
            $this->Update(); // Boost oder Betriebsmodus am Gerät geändert
            return;
        }
        // Temperatur, Luftfeuchte, Ventile: nur Anzeige aktualisieren
        $this->ReadSensors();
        $this->UpdateTile();
    }

    public function RequestAction($Ident, $Value)
    {
        $this->settingsMemo = null;
        switch ($Ident) {
            case 'Betriebsart':
                $this->SetValue('Betriebsart', (int) $Value);
                $this->ClearOverride();
                $this->StopBoost();
                break;
            case 'Boost':
                if ($Value) {
                    $this->StartBoost();
                } else {
                    $this->StopBoost();
                }
                break;
            case 'Soll':
                $this->StartOverride((float) $Value);
                break;
            case 'Design':
            case 'DesignHandy':
                $v = (int) $Value;
                if ($v === -1 || array_key_exists($v, HZHelper::DESIGNS)) { // unbekannte Werte ignorieren
                    $this->SetValue($Ident, $v);
                }
                break;
            case 'SollStep':
                $this->StartOverride((float) $this->GetValue('Soll') + (float) $Value);
                break;
            case 'Reset':
                $this->SetValue('Betriebsart', HZHelper::OP_AUTO);
                $this->ClearOverride();
                $this->StopBoost();
                break;
            case 'FeiertagWieSonntag':
            case 'PushAktiv':
                $this->SetValue($Ident, (bool) $Value);
                break;
            case 'TempStep':
                // Wert aus der Kachel: "Modus:Delta", z. B. "5:0.5"
                [$mode, $delta] = array_map('floatval', explode(':', (string) $Value) + [0, 0]);
                $ident = HZHelper::TEMP_IDENTS[(int) $mode] ?? null;
                if ($ident !== null) {
                    $this->SetValue($ident, $this->ClampTemp((float) $this->GetValue($ident) + $delta));
                }
                break;
            default:
                if (in_array($Ident, HZHelper::TEMP_IDENTS, true)) {
                    $this->SetValue($Ident, $this->ClampTemp((float) $Value));
                } elseif (strpos($Ident, 'Anzeige_') === 0 && isset(HZHelper::SHOW_ITEMS[substr($Ident, 8)])) {
                    $this->SetValue($Ident, (bool) $Value);
                } else {
                    throw new Exception('Unbekannter Ident: ' . $Ident);
                }
        }
        $this->Update();
    }

    // ------------------------------------------------------------------ Öffentliche Funktionen

    /**
     * Ermittelt den aktiven Modus nach der Rangfolge und schreibt die Solltemperatur.
     * Wird jede Minute, bei Schaltpunkten und bei jedem Ereignis aufgerufen.
     */
    public function Update()
    {
        if (!$this->applying && !$this->IsLoaded()) {
            return;
        }
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        // Nie zwei Durchläufe gleichzeitig (Minutentakt, Schaltpunkt, Fenster, Zentrale können zusammenfallen):
        // sonst doppelte Funkbefehle und verlorene Einträge in Sende- und Schaltprotokoll. Der zweite wartet.
        $lock = 'HZR_Update_' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($lock, 15000);
        if (!$locked) {
            $this->SendDebug('Update', 'Sperre nach 15 s nicht frei, rechne trotzdem', 0);
        }
        try {
            $this->DoUpdate();
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($lock);
            }
        }
    }

    private function DoUpdate(): void
    {
        $this->settingsMemo = null; // Einstellungen der Zentrale einmal je Durchlauf frisch holen
        $this->UpdatePlanLabels();
        $now = time();
        $s = $this->GetSettings();

        $this->SyncDeviceBoost($now);

        // Abgelaufene Zustände aufräumen
        $boostUntil = $this->ReadAttributeInteger('BoostUntil');
        if ($boostUntil > 0 && $now >= $boostUntil) {
            $this->StopBoost(false);
        }
        $overrideUntil = (int) $this->GetValue('OverrideBis');
        if ($overrideUntil > 0 && $now >= $overrideUntil) {
            $this->ClearOverride();
        }

        $this->ReadSensors();
        $ist = (float) $this->GetValue('Ist');
        $op = (int) $this->GetValue('Betriebsart');
        $plan = $this->ModeAt($now);
        $base = $op === HZHelper::OP_AUTO ? $plan['mode'] : $op - 1;
        $house = (int) $s['houseMode'];
        $override = (int) $this->GetValue('OverrideBis') > $now;
        $boost = (bool) $this->GetValue('Boost');
        $setpoint = null;

        // Rangfolge: die erste zutreffende Regel gewinnt
        if ($this->GetValue('Fenster')) {
            $mode = HZHelper::MODE_FROST;
            $since = $this->ReadAttributeInteger('WindowSince');
            $reason = 'Fenster offen' . ($since > 0 ? ' seit ' . date('H:i', $since) : '');
        } elseif ($house === HZHelper::HOUSE_AUS) {
            $mode = HZHelper::MODE_AUS;
            $reason = $s['summer'] ? 'Sommerabschaltung' : 'Hausmodus Aus';
        } elseif ($boost) {
            $mode = HZHelper::MODE_BOOST;
            $devMin = $this->DeviceBoostMinutes();
            $reason = $devMin > 0 ? 'am Gerät, noch ' . $devMin . ' min' : 'bis ' . date('H:i', $this->ReadAttributeInteger('BoostUntil'));
        } elseif ($override) {
            $mode = $base;
            $setpoint = $this->ReadAttributeFloat('OverrideTemp');
            $reason = 'Manuell ' . HZHelper::FormatTemp($setpoint) . ' bis ' . $this->FormatWhen((int) $this->GetValue('OverrideBis'));
        } elseif ($house === HZHelper::HOUSE_URLAUB) {
            $mode = HZHelper::MODE_FROST;
            $until = (int) ($s['vacationUntil'] ?? 0);
            $reason = 'Urlaub' . ($until > 0 ? ' bis ' . date('d.m.', $until) : '');
        } elseif ($house === HZHelper::HOUSE_ABWESEND) {
            $mode = HZHelper::MODE_ABWESEND;
            $reason = $s['presenceAway'] ? 'Niemand zu Hause' : 'Hausmodus Abwesend';
        } elseif ($op !== HZHelper::OP_AUTO) {
            $mode = $base;
            $reason = 'fest gewählt';
        } else {
            $mode = $plan['mode'];
            $reason = $plan['holiday'] !== '' ? 'Feiertag: ' . $plan['holiday'] : 'Wochenplan';
            $presenceID = $this->ReadPropertyInteger('PresenceID');
            if ($mode === HZHelper::MODE_KOMFORT && $presenceID > 0 && IPS_VariableExists($presenceID)) {
                $last = max($this->ReadAttributeInteger('LastMotion'), (int) IPS_GetVariable($presenceID)['VariableChanged']);
                if (!GetValue($presenceID) && $now - $last > $this->ReadPropertyInteger('PresenceMinutes') * 60) {
                    $mode = HZHelper::MODE_ECO;
                    $reason = 'Keine Bewegung seit ' . date('H:i', $last);
                }
            }
        }

        if ($setpoint === null) {
            if ($mode === HZHelper::MODE_AUS) {
                $setpoint = $this->ReadPropertyFloat('OffSetpoint');
            } elseif ($mode === HZHelper::MODE_BOOST) {
                $setpoint = $this->ReadPropertyFloat('BoostSetpoint');
            } else {
                $setpoint = (float) $this->GetValue(HZHelper::TEMP_IDENTS[$mode]);
            }
        }

        // Sicherheits-Frostgrenze
        $minTemp = (float) $s['minTemp'];
        if ($this->GetTempID() > 0 && $ist > 0 && $ist < $minTemp && $setpoint < $minTemp + 2) {
            $mode = HZHelper::MODE_FROST;
            $setpoint = max((float) $this->GetValue('Temp_Frost'), $minTemp + 2);
            $reason = 'Sicherheits-Frostgrenze, innen ' . HZHelper::FormatTemp($ist);
        }

        $this->LogSwitch($mode, $setpoint, $reason);
        $this->SetValueIfChanged('AktiverModus', $mode);
        $this->SetValueIfChanged('Grund', $reason);
        $this->SetValueIfChanged('Status', HZHelper::MODE_NAMES[$mode] . ' (' . $reason . ')');
        $this->SetValueIfChanged('Soll', $setpoint);

        if (!($mode === HZHelper::MODE_BOOST && $this->HMID() > 0)) {
            $this->WriteSetpoint($setpoint); // bei Homematic-Boost regelt das Gerät selbst
        }
        $this->WriteBoostSwitch($mode === HZHelper::MODE_BOOST);
        $this->UpdateSchedulesActive($plan);
        $this->SetValueIfChanged('NaechsteSchaltungen', $this->NextSwitchText());
        $this->UpdateHidden();
        $this->UpdateTile();
        $this->NotifyOverview();
        $this->CheckNotifications($s);
    }

    // ------------------------------------------------------------------ Push-Nachrichten (über die Zentrale)

    /** Störung, lange offenes Fenster und Funkpause je einmal melden (und wenn sie vorbei sind). */
    private function CheckNotifications(array $s): void
    {
        $n = $s['notify'] ?? [];
        if (empty($n['on']) || !$this->GetValue('PushAktiv')) {
            return; // hausweit oder für diesen Raum ausgeschaltet
        }
        // Nach dem Start erst 10 min abwarten: Geräte melden sich nach einem Neustart erst nach und nach
        if (time() - $this->ReadAttributeInteger('StartTime') < 600) {
            return;
        }
        if (!empty($n['fault'])) {
            $fault = $this->HasFault() ? (string) $this->GetValue('Stoerung') : 'OK';
            $last = $this->ReadAttributeString('NotifiedFault');
            if ($fault !== $last) {
                $text = $fault !== 'OK' ? 'Störung: ' . $fault : 'Störung behoben, alle Geräte melden wieder.';
                if ($this->SendNotify($text)) {
                    $this->WriteAttributeString('NotifiedFault', $fault);
                }
            }
        }
        $minutes = (int) ($n['window'] ?? 0);
        if ($minutes > 0) {
            $since = $this->ReadAttributeInteger('WindowSince');
            $long = (bool) $this->GetValue('Fenster') && $since > 0 && time() - $since >= $minutes * 60;
            $notified = $this->ReadAttributeBoolean('NotifiedWindow');
            if ($long && !$notified) {
                if ($this->SendNotify('Fenster seit ' . date('H:i', $since) . ' offen (' . intdiv(time() - $since, 60) . ' min). Heizung steht auf Frostschutz.')) {
                    $this->WriteAttributeBoolean('NotifiedWindow', true);
                }
            } elseif (!$this->GetValue('Fenster') && $notified) {
                $this->WriteAttributeBoolean('NotifiedWindow', false); // kein Extra-Hinweis beim Schließen
            }
        }
        if (!empty($n['pause'])) {
            $pause = (string) $this->GetValue('Funkpause');
            $last = $this->ReadAttributeString('NotifiedPause');
            if ($pause !== '' && $last === '') {
                if ($this->SendNotify('Funkpause: Raum sendet vorübergehend nicht (' . $pause . ').')) {
                    $this->WriteAttributeString('NotifiedPause', $pause);
                }
            } elseif ($pause === '' && $last !== '') {
                $this->WriteAttributeString('NotifiedPause', ''); // Pause vorbei: still zurücksetzen
            }
        }
    }

    private function SendNotify(string $text): bool
    {
        $central = $this->GetCentralID();
        if ($central === 0 || IPS_GetInstance($central)['InstanceStatus'] !== 102) {
            return false;
        }
        try {
            @HZZ_Notify($central, $this->InstanceID, $text);
        } catch (\Throwable $e) {
        }
        return true; // einmal versucht reicht (Fehler stehen im Log der Zentrale), sonst käme jede Minute ein neuer Versuch
    }

    // ------------------------------------------------------------------ Archiv

    /** Ist, Soll und Luftfeuchte je nach Auswahl im Archiv aufzeichnen oder nicht (Daten bleiben beim Ausschalten erhalten). */
    private function EnsureArchive(): void
    {
        if (!function_exists('AC_GetLoggingStatus')) {
            return;
        }
        $archives = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        if (count($archives) === 0) {
            return;
        }
        $archive = $archives[0];
        $changed = false;
        $wanted = [
            'Ist'         => $this->ReadPropertyBoolean('ArchiveIst'),
            'Soll'        => $this->ReadPropertyBoolean('ArchiveSoll'),
            'Luftfeuchte' => $this->ReadPropertyBoolean('ArchiveFeuchte') && $this->GetHumidityID() > 0, // ohne Quelle stünde dort dauerhaft 0
        ];
        foreach ($wanted as $ident => $on) {
            $id = $this->GetIDForIdent($ident);
            try {
                $logged = (bool) AC_GetLoggingStatus($archive, $id);
                if ($on && !$logged) {
                    AC_SetLoggingStatus($archive, $id, true);
                    AC_SetAggregationType($archive, $id, 0); // Standard (Mittelwerte)
                    $changed = true;
                } elseif (!$on && $logged) {
                    AC_SetLoggingStatus($archive, $id, false); // nur die Aufzeichnung endet, die Daten bleiben
                    $changed = true;
                }
            } catch (\Throwable $e) {
                $this->LogMessage('Archiv für ' . $ident . ' konnte nicht eingeschaltet werden: ' . $e->getMessage(), KL_WARNING);
            }
        }
        if ($changed) {
            IPS_ApplyChanges($archive);
        }
    }

    /** Hausübersicht der Zentrale nur bei Änderung der Kurzinfo anstoßen. */
    private function NotifyOverview(): void
    {
        $state = $this->GetState();
        $hash = md5($state);
        if ($hash === $this->ReadAttributeString('OverviewHash')) {
            return;
        }
        $central = $this->GetCentralID();
        if ($central > 0 && IPS_GetInstance($central)['InstanceStatus'] === 102) {
            try {
                @HZZ_RoomStateChanged($central, $this->InstanceID, $state); // Zustand gleich mitgeben
                $this->WriteAttributeString('OverviewHash', $hash); // erst merken, wenn die Zentrale es erhalten hat
            } catch (\Throwable $e) {
            }
        }
    }

    /** Sollwert neu ermitteln und fest an alle Geräte senden (z. B. wenn die Zentrale wieder da ist). */
    public function Resync()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $this->WriteAttributeBoolean('ForceWrite', true);
        $this->Update();
    }

    public function WindowTimer()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $this->settingsMemo = null;
        $this->SetTimerInterval('WindowTimer', 0);
        $raw = $this->ReadWindowRaw();
        if ($raw !== (bool) $this->GetValue('Fenster')) {
            $this->ApplyWindow($raw);
        }
    }

    public function EndBoost()
    {
        if (!$this->IsLoaded()) {
            return;
        }
        $this->StopBoost();
        $this->Update();
    }

    /** Setzt die Temperaturen je Modus, JSON {"1":7.0,"2":16.0,...}. */
    public function SetModeTemperatures(string $Json)
    {
        $temps = json_decode((string) $Json, true);
        if (!is_array($temps)) {
            return;
        }
        foreach (HZHelper::TEMP_IDENTS as $mode => $ident) {
            if (isset($temps[$mode])) {
                $this->SetValue($ident, $this->ClampTemp((float) $temps[$mode]));
            }
        }
        $this->Update();
    }

    /** Kurzer Status für die Zentrale. */
    public function GetState(): string
    {
        if (!$this->IsLoaded()) {
            return ''; // Zentrale nimmt dann den zuletzt bekannten Zustand
        }
        return json_encode([
            'mode'     => (int) $this->GetValue('AktiverModus'),
            'window'   => (bool) $this->GetValue('Fenster'),
            'override' => (int) $this->GetValue('OverrideBis') > time(),
            'boost'    => (bool) $this->GetValue('Boost'),
            'id'       => $this->InstanceID,
            'name'     => IPS_GetName($this->InstanceID),
            'ist'      => (float) $this->GetValue('Ist'),
            'soll'     => (float) $this->GetValue('Soll'),
            'reason'   => (string) $this->GetValue('Grund'),
            'fault'    => $this->HasFault() ? (string) $this->GetValue('Stoerung') : '',
            'today'    => $this->TodaySegments(),
            'humidity' => ($this->GetHumidityID() > 0 && IPS_VariableExists($this->GetHumidityID())) ? (float) GetValue($this->GetHumidityID()) : null,
            'op'       => (int) $this->GetValue('Betriebsart'),
            'next'     => (string) $this->GetValue('NaechsteSchaltungen'),
            'valve'    => (string) $this->GetValue('Ventil'),
            'windowSince' => $this->ReadAttributeInteger('WindowSince') > 0 ? date('H:i', $this->ReadAttributeInteger('WindowSince')) : '',
        ]);
    }

    /** Löscht beide Wochenpläne und legt sie mit Standardwerten neu an. */
    public function ResetSchedules()
    {
        $this->EnsureSchedules(true);
        $this->RegisterPlanMessages(); // neue Pläne haben neue IDs: Änderungen daran sonst nicht mehr bemerkt
        $this->Update();
        echo 'Wochenpläne wurden auf Standard zurückgesetzt.';
    }

    public function GetVisualizationTile()
    {
        $this->settingsMemo = null;
        $html = file_get_contents(__DIR__ . '/module.html');
        $state = json_encode($this->BuildTileState());
        return $html . '<script>handleMessage(' . json_encode($state) . ');</script>';
    }

    // ------------------------------------------------------------------ Einstellungen

    private function GetCentralID(): int
    {
        $id = $this->ReadPropertyInteger('CentralID');
        if ($id > 0 && IPS_InstanceExists($id)) {
            return $id;
        }
        $list = IPS_GetInstanceListByModuleID(self::CENTRAL_GUID);
        return $list[0] ?? 0;
    }

    /** Einstellungen der Zentrale, je Durchlauf nur einmal abgefragt (vorher bis zu 6 Abfragen pro Minute und Raum). */
    private $settingsMemo = null;
    private $settingsMemoTime = 0.0;

    private function GetSettings(): array
    {
        if ($this->settingsMemo !== null && microtime(true) - $this->settingsMemoTime < 5) {
            return $this->settingsMemo;
        }
        $this->settingsMemo = $this->FetchSettings();
        $this->settingsMemoTime = microtime(true);
        return $this->settingsMemo;
    }

    private function FetchSettings(): array
    {
        $defaults = [
            'houseMode'       => HZHelper::HOUSE_AUTO,
            'summer'          => false,
            'presenceAway'    => false,
            'boostMinutes'    => 30,
            'overrideMode'    => 0,
            'overrideMinutes' => 120,
            'windowOpen'      => 60,
            'windowClose'     => 30,
            'minTemp'         => 5.0,
            'defaults'        => HZHelper::DEFAULT_TEMPS,
            'nextHoliday'     => '',
        ];
        $central = $this->GetCentralID();
        if ($central > 0) {
            $json = false;
            // Nur fragen, wenn die Zentrale bereit ist (beim Anlegen oder Systemstart ist sie es kurz nicht)
            if (IPS_GetInstance($central)['InstanceStatus'] === 102) {
                try {
                    $json = @HZZ_GetSettings($central);
                } catch (\Throwable $e) {
                    $json = false;
                }
            }
            $data = is_string($json) ? json_decode($json, true) : null;
            if (is_array($data)) {
                if ($this->ReadAttributeString('CentralCache') !== $json) {
                    $this->WriteAttributeString('CentralCache', $json);
                }
                if ($this->ReadAttributeBoolean('CentralLost')) {
                    // Zentrale ist zurück: einmal fest senden
                    $this->WriteAttributeBoolean('CentralLost', false);
                    $this->WriteAttributeBoolean('ForceWrite', true);
                    $this->LogMessage('Zentrale wieder erreichbar, Sollwert wird neu gesendet', KL_NOTIFY);
                }
                return $this->ApplyVacationEnd(array_merge($defaults, $data));
            }
        }
        // Zentrale fehlt: mit den zuletzt bekannten Werten weiterrechnen
        $cache = json_decode((string) $this->ReadAttributeString('CentralCache'), true);
        if ($central > 0 && !$this->ReadAttributeBoolean('CentralLost')) {
            $this->WriteAttributeBoolean('CentralLost', true);
            $this->LogMessage('Zentrale nicht erreichbar, Raum rechnet mit den zuletzt bekannten Einstellungen weiter', KL_WARNING);
        }
        return $this->ApplyVacationEnd(is_array($cache) ? array_merge($defaults, $cache) : $defaults);
    }

    /** Urlaubsende auch ohne Zentrale berücksichtigen (inklusive Vorheizen). */
    private function ApplyVacationEnd(array $s): array
    {
        $until = (int) ($s['vacationUntil'] ?? 0);
        $preheat = (int) ($s['preheatHours'] ?? 0) * 3600;
        if ((int) $s['houseMode'] === HZHelper::HOUSE_URLAUB && $until > 0 && time() >= $until - $preheat) {
            $s['houseMode'] = HZHelper::HOUSE_AUTO;
        }
        return $s;
    }

    /** Feiertage rechnet der Raum selbst, mit Bundesland und eigenen Tagen aus der (zwischengespeicherten) Zentrale. */
    private function GetHolidayName(int $ts): string
    {
        $cache = json_decode((string) $this->ReadAttributeString('CentralCache'), true);
        if (!is_array($cache) || !array_key_exists('bundesland', $cache)) {
            return '';
        }
        $list = HZHelper::Holidays((int) date('Y', $ts), (string) $cache['bundesland'], (array) ($cache['extraHolidays'] ?? []));
        return $list[date('Y-m-d', $ts)] ?? '';
    }

    private function GetList(string $property): array
    {
        $list = json_decode((string) $this->ReadPropertyString($property), true);
        return is_array($list) ? $list : [];
    }

    /** Homematic-Datenpunkte, auf die nie geschrieben werden darf (nur lesbar bzw. Status). */
    private const READONLY_IDENTS = ['CONTROL_MODE', 'BOOST_STATE', 'VALVE_STATE', 'ACTUAL_TEMPERATURE', 'ACTUAL_HUMIDITY',
        'HUMIDITY', 'TEMPERATURE', 'WINDOW_OPEN_REPORTING', 'FAULT_REPORTING', 'BATTERY_STATE', 'LEVEL', 'SET_POINT_MODE'];

    /** Eigene Fehlercodes setzen; kennt Symcon den Code noch nicht (Modul nicht neu geladen), stattdessen "inaktiv". */
    private function SetStatusSafe(int $code): void
    {
        try {
            $this->SetStatus($code);
        } catch (\Throwable $e) {
            $this->SetStatus(104);
        }
    }

    /** Formular mit Klartext-Hinweis, welche eingetragene Variable das Modul nicht beschreibt. */
    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $problems = [];
        foreach ($this->GetSetpointTargetsChecked()[1] as $id) {
            $problems[] = '„Solltemperatur schreiben an“: ' . $this->VarLabel($id);
        }
        if ($this->IsReadonlyBoostSwitch()) {
            $problems[] = '„Boost-Schalter“: ' . $this->VarLabel($this->ReadPropertyInteger('BoostSwitchID'));
        }
        if ($problems && is_array($form)) {
            array_unshift($form['elements'], [
                'type'    => 'Label',
                'bold'    => true,
                'caption' => 'Bitte austragen, dorthin schreibt das Modul nicht (Homematic-Thermostat oder nur lesbar): '
                    . implode(' · ', $problems)
                    . '. Ein klassisches Homematic-Thermostat stattdessen unter „Homematic (klassisch)“ wählen.',
            ]);
        }
        return json_encode($form);
    }

    private function VarLabel(int $id): string
    {
        return IPS_GetName(IPS_GetParent($id)) . ' › ' . IPS_GetName($id) . ' (ID ' . $id . ')';
    }

    private function GetSetpointTargets(): array
    {
        return $this->GetSetpointTargetsChecked()[0];
    }

    /** [gültige Ziele, abgelehnte Ziele]. Abgelehnt: nur lesbare Datenpunkte und Ziele im gewählten Homematic-Gerät (das bekommt MANU_MODE). */
    private function GetSetpointTargetsChecked(): array
    {
        $ids = [];
        $rejected = [];
        $hm = $this->HMID();
        foreach ($this->GetList('SetpointTargets') as $row) {
            $id = (int) ($row['VariableID'] ?? 0);
            if ($id <= 0 || !IPS_VariableExists($id)) {
                continue;
            }
            $ident = IPS_GetObject($id)['ObjectIdent'];
            $parent = IPS_GetParent($id);
            // Variablen eines klassischen Homematic-Thermostats (Kanal mit CONTROL_MODE) nie direkt beschreiben:
            // dafür gibt es "Homematic (klassisch)", das sauber MANU_MODE sendet.
            $hmThermostat = @IPS_GetObjectIDByIdent('CONTROL_MODE', $parent) !== false;
            if (in_array($ident, self::READONLY_IDENTS, true) || ($hm > 0 && $parent === $hm) || $hmThermostat) {
                $rejected[] = $id;
                continue;
            }
            $ids[] = $id;
        }
        return [$ids, $rejected];
    }

    private function GetFeedbackID(): int
    {
        $id = $this->ReadPropertyInteger('SetpointFeedbackID');
        if ($id > 0 && IPS_VariableExists($id)) {
            return $id;
        }
        $hm = $this->HMVar('SET_TEMPERATURE');
        if ($hm > 0) {
            return $hm;
        }
        return $this->GetSetpointTargets()[0] ?? 0;
    }

    // ------------------------------------------------------------------ Klassisches Homematic

    /** Gewählte Homematic-Instanz (Kanal des Wandthermostats) oder 0. */
    private function HMID(): int
    {
        $id = $this->ReadPropertyInteger('HMInstanceID');
        return ($id > 0 && IPS_InstanceExists($id)) ? $id : 0;
    }

    /** Variable eines Homematic-Datenpunkts (Ident = Datenpunktname) oder 0. */
    private function HMVar(string $ident): int
    {
        $hm = $this->HMID();
        if ($hm === 0) {
            return 0;
        }
        $id = @IPS_GetObjectIDByIdent($ident, $hm);
        return ($id !== false && IPS_VariableExists($id)) ? $id : 0;
    }

    private function GetTempID(): int
    {
        $id = $this->ReadPropertyInteger('TempID');
        return ($id > 0 && IPS_VariableExists($id)) ? $id : $this->HMVar('ACTUAL_TEMPERATURE');
    }

    private function GetHumidityID(): int
    {
        $id = $this->ReadPropertyInteger('HumidityID');
        if ($id > 0 && IPS_VariableExists($id)) {
            return $id;
        }
        foreach (['ACTUAL_HUMIDITY', 'HUMIDITY'] as $ident) {
            $hm = $this->HMVar($ident);
            if ($hm > 0) {
                return $hm;
            }
        }
        // Kein Feld gesetzt: Luftfeuchte im selben Gerät wie die Ist-Temperatur suchen
        $temp = $this->ReadPropertyInteger('TempID');
        if ($temp > 0 && IPS_VariableExists($temp)) {
            $parent = IPS_GetParent($temp);
            foreach (['ACTUAL_HUMIDITY', 'HUMIDITY'] as $ident) {
                $hid = @IPS_GetObjectIDByIdent($ident, $parent);
                if ($hid !== false && IPS_VariableExists($hid)) {
                    return $hid;
                }
            }
        }
        return 0;
    }

    /** Restminuten eines Boosts am Gerät (Homematic CONTROL_MODE 3 bzw. BOOST_STATE), sonst 0. */
    private function DeviceBoostMinutes(): int
    {
        if ($this->HMID() === 0) {
            return 0;
        }
        $cm = $this->HMVar('CONTROL_MODE');
        $bs = $this->HMVar('BOOST_STATE');
        $minutes = $bs > 0 ? (int) GetValue($bs) : 0;
        if ($minutes > 0 || ($cm > 0 && (int) GetValue($cm) === 3)) {
            return max(1, $minutes);
        }
        return 0;
    }

    /** Boost am Gerät erkennen und Ende eines Geräte-Boosts übernehmen. */
    private function SyncDeviceBoost(int $now): void
    {
        if ($this->HMID() === 0) {
            return;
        }
        $minutes = $this->DeviceBoostMinutes();
        if ($minutes > 0) {
            if (!$this->GetValue('Boost')) {
                $this->SetValue('Boost', true);
                $this->WriteAttributeInteger('BoostStart', $now);
            }
            $this->WriteAttributeInteger('BoostUntil', $now + $minutes * 60);
            $this->WriteAttributeBoolean('DeviceBoostSeen', true);
        } elseif ($this->GetValue('Boost') && ($this->ReadAttributeBoolean('DeviceBoostSeen') || $now - $this->ReadAttributeInteger('BoostStart') > 120)) {
            $this->StopBoost(); // Gerät hat den Boost beendet
        }
    }

    private function GetWindowRows(): array
    {
        $rows = [];
        foreach ($this->GetList('Windows') as $row) {
            $id = (int) ($row['VariableID'] ?? 0);
            if ($id > 0 && IPS_VariableExists($id)) {
                $rows[] = ['VariableID' => $id, 'Invert' => !empty($row['Invert']), 'Type' => (int) ($row['Type'] ?? 0)];
            }
        }
        $hm = $this->HMVar('WINDOW_OPEN_REPORTING');
        if ($hm > 0 && $this->ReadPropertyBoolean('HMUseWindow')) {
            $rows[] = ['VariableID' => $hm, 'Invert' => false];
        }
        return $rows;
    }

    private function GetWindowIDs(): array
    {
        return array_column($this->GetWindowRows(), 'VariableID');
    }

    private function GetWatchedVariables(): array
    {
        $ids = $this->GetWindowIDs();
        $ids[] = $this->GetTempID();
        $ids[] = $this->GetHumidityID();
        $ids[] = $this->ReadPropertyInteger('PresenceID');
        $ids[] = $this->HMVar('CONTROL_MODE');
        $ids[] = $this->HMVar('BOOST_STATE');
        $ids[] = $this->GetFeedbackID();
        foreach ($this->GetList('Valves') as $row) {
            $ids[] = (int) ($row['VariableID'] ?? 0);
        }
        return array_values(array_unique(array_filter($ids, function ($id) {
            return $id > 0 && IPS_VariableExists($id);
        })));
    }

    // ------------------------------------------------------------------ Sensoren

    private function ReadSensors(): void
    {
        $temp = $this->GetTempID();
        if ($temp > 0) {
            $this->SetValueIfChanged('Ist', round((float) GetValue($temp), 1));
        }
        $hum = $this->GetHumidityID();
        if ($hum > 0 && IPS_VariableExists($hum)) {
            $this->SetValueIfChanged('Luftfeuchte', round((float) GetValue($hum), 1));
        }

        $valves = $this->ReadValves();
        $stale = false;
        $parts = [];
        foreach ($valves as $v) {
            $parts[] = $v['value'] . ' %';
            $stale = $stale || $v['stale'];
        }
        $this->SetValueIfChanged('Ventil', $parts ? implode(' / ', $parts) : '–');
        $this->UpdateFault();
    }

    /** Geräte-Erreichbarkeit: Thermostat, Stellantriebe und Fensterkontakte, die länger nichts gemeldet haben. */
    private function UpdateFault(): void
    {
        $minutes = (int) ($this->GetSettings()['deviceTimeout'] ?? 120);
        $ids = [];
        if ($minutes > 0) {
            $ids[] = $this->GetTempID();
            foreach ($this->GetList('Valves') as $row) {
                $ids[] = (int) ($row['VariableID'] ?? 0);
            }
            foreach ($this->GetWindowRows() as $row) {
                $ids[] = $row['VariableID'];
            }
        } elseif ($this->ReadPropertyInteger('ValveStaleHours') > 0) {
            // ältere Einstellung, nur noch wirksam, wenn die Überwachung in der Zentrale aus ist
            $minutes = $this->ReadPropertyInteger('ValveStaleHours') * 60;
            foreach ($this->GetList('Valves') as $row) {
                $ids[] = (int) ($row['VariableID'] ?? 0);
            }
        }
        // Je Gerät zählt die jüngste Meldung irgendeiner seiner Variablen: Ein Wert, der nur bei Änderung kommt
        // (z. B. „Fenster offen“ am Thermostat), macht das Gerät nicht „nicht erreichbar“, solange es anderes meldet.
        $latest = [];
        foreach (array_unique($ids) as $id) {
            if ($id <= 0 || !IPS_VariableExists($id)) {
                continue;
            }
            $name = $this->DeviceName($id);
            $latest[$name] = max($latest[$name] ?? 0, $this->DeviceLastUpdate($id));
        }
        $problems = [];
        foreach ($latest as $name => $updated) {
            if (time() - $updated > $minutes * 60) {
                $problems[$name] = $name . ' nicht erreichbar seit ' . ($updated >= mktime(0, 0, 0) ? date('H:i', $updated) : date('d.m. H:i', $updated));
            }
        }
        $text = $problems ? implode(' · ', array_values($problems)) : 'OK';
        $old = (string) $this->GetValue('Stoerung');
        if ($old !== $text) {
            $this->SetValue('Stoerung', $text);
            $this->LogEvent($text === 'OK' ? 'Störung behoben' : 'Störung: ' . $text);
        }
    }

    /** Jüngste Meldung des Geräts: alle Variablen der Instanz über der Variable, sonst nur die Variable. */
    private function DeviceLastUpdate(int $id): int
    {
        $parent = IPS_GetParent($id);
        if ($parent <= 0 || !IPS_InstanceExists($parent)) {
            return (int) IPS_GetVariable($id)['VariableUpdated'];
        }
        $last = 0;
        foreach (IPS_GetChildrenIDs($parent) as $child) {
            if (IPS_VariableExists($child)) {
                $last = max($last, (int) IPS_GetVariable($child)['VariableUpdated']);
            }
        }
        return $last;
    }

    /** Name des Geräts: die Instanz über der Variable, sonst die Variable selbst. */
    private function DeviceName(int $id): string
    {
        $parent = IPS_GetParent($id);
        return ($parent > 0 && IPS_InstanceExists($parent)) ? IPS_GetName($parent) : IPS_GetName($id);
    }

    private function HasFault(): bool
    {
        return (string) $this->GetValue('Stoerung') !== 'OK' && (string) $this->GetValue('Stoerung') !== '';
    }

    private function ReadValves(): array
    {
        $result = [];
        $staleHours = $this->ReadPropertyInteger('ValveStaleHours');
        foreach ($this->GetList('Valves') as $index => $row) {
            $id = (int) ($row['VariableID'] ?? 0);
            if ($id <= 0 || !IPS_VariableExists($id)) {
                continue;
            }
            $var = IPS_GetVariable($id);
            $value = GetValue($id);
            if (is_bool($value)) {
                $percent = $value ? 100.0 : 0.0;
            } else {
                $percent = (float) $value;
                $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
                $max = null;
                if ($profile !== '' && IPS_VariableProfileExists($profile)) {
                    $max = (float) IPS_GetVariableProfile($profile)['MaxValue'];
                }
                if (is_float($value) && (($max !== null && $max > 0 && $max <= 1.0) || ($max === null && $percent <= 1.0))) {
                    $percent *= 100;
                }
            }
            $name = trim((string) ($row['Name'] ?? ''));
            $result[] = [
                'name'  => $name !== '' ? $name : 'Stellantrieb ' . ($index + 1),
                'value' => (int) round(max(0, min(100, $percent))),
                'stale' => $staleHours > 0 && time() - (int) $var['VariableUpdated'] > $staleHours * 3600,
            ];
        }
        return $result;
    }

    // ------------------------------------------------------------------ Fenster

    private function ReadWindowRaw(): bool
    {
        $tilted = $this->ReadPropertyBoolean('TiltedAsOpen');
        foreach ($this->GetWindowRows() as $row) {
            $id = $row['VariableID'];
            $value = GetValue($id);
            if (is_bool($value)) {
                $open = !empty($row['Invert']) ? !$value : $value;
            } elseif (is_int($value)) {
                if ($this->IsBinaryContact($id, (int) ($row['Type'] ?? 0))) {
                    $open = $value >= 1; // Kontakt 0 zu / 1 offen (z. B. Homematic IP HmIP-SWDO)
                } else {
                    // Drehgriff: 0 zu, 1 gekippt, 2 offen
                    $open = $value >= 2 || ($value === 1 && $tilted);
                }
                if (!empty($row['Invert'])) {
                    $open = !$open;
                }
            } else {
                $open = (bool) $value;
            }
            if ($open) {
                return true;
            }
        }
        return false;
    }

    /** Fensterkontakt mit Integer-Wert: nur 0/1 (Kontakt) oder 0/1/2 (Drehgriff)? Typ 1 = Kontakt, 2 = Drehgriff, 0 = am Profil erkennen. */
    private function IsBinaryContact(int $id, int $type): bool
    {
        if ($type === 1) {
            return true;
        }
        if ($type === 2) {
            return false;
        }
        $var = IPS_GetVariable($id);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
        if ($profile === '' || !IPS_VariableProfileExists($profile)) {
            return false; // unbekannt: wie bisher (Drehgriff)
        }
        $p = IPS_GetVariableProfile($profile);
        $max = (float) $p['MaxValue'];
        foreach ($p['Associations'] ?? [] as $a) {
            $max = max($max, (float) $a['Value']);
        }
        return $max <= 1.0;
    }

    /** Das Homematic-Thermostat meldet selbst „Fenster offen“ (auch wenn die Übernahme ausgeschaltet ist). */
    private function WindowOpenAtDevice(): bool
    {
        $id = $this->HMVar('WINDOW_OPEN_REPORTING');
        return $id > 0 && (bool) GetValue($id);
    }

    private function OnWindowChange(): void
    {
        $raw = $this->ReadWindowRaw();
        if ($raw !== $this->lastRawWindow()) {
            $this->WriteAttributeInteger('WindowRawTime', time());
            // Das Thermostat senkt beim Öffnen oft selbst ab, und diese Meldung kann vor der des Kontakts kommen.
            // Wurde gerade eben deshalb ein Override erkannt: wieder verwerfen.
            if ($raw && time() - $this->ReadAttributeInteger('DeviceOverrideTime') < 180 && (int) $this->GetValue('OverrideBis') > time()) {
                $this->SendDebug('Feedback', 'Override war die Fensterabsenkung des Geräts, verworfen', 0);
                $this->ClearOverride();
                $this->WriteAttributeInteger('DeviceOverrideTime', 0);
                $this->Update();
            }
        }
        $this->SetBuffer('RawWindow', $raw ? '1' : '0');
        if ($raw === (bool) $this->GetValue('Fenster')) {
            $this->SetTimerInterval('WindowTimer', 0);
            return;
        }
        $s = $this->GetSettings();
        $delay = (int) ($raw ? $s['windowOpen'] : $s['windowClose']);
        if ($delay <= 0) {
            $this->ApplyWindow($raw);
        } else {
            $this->SetTimerInterval('WindowTimer', $delay * 1000);
        }
    }

    private function lastRawWindow(): bool
    {
        $b = $this->GetBuffer('RawWindow');
        return $b === '' ? (bool) $this->GetValue('Fenster') : $b === '1';
    }

    private function ApplyWindow(bool $open): void
    {
        $this->SetValue('Fenster', $open);
        $this->WriteAttributeInteger('WindowSince', $open ? time() : 0);
        $this->Update();
    }

    // ------------------------------------------------------------------ Boost und Override

    private function StartBoost(): void
    {
        $minutes = max(1, (int) $this->GetSettings()['boostMinutes']);
        $until = time() + $minutes * 60;
        $this->WriteAttributeInteger('BoostUntil', $until);
        $this->WriteAttributeInteger('BoostStart', time());
        $this->SetValue('Boost', true);
        $hm = $this->HMID();
        if ($hm > 0) {
            // Homematic: Gerätebefehl, die Dauer bestimmt das Gerät (Rückmeldung über BOOST_STATE)
            if (function_exists('HM_WriteValueBoolean') && @HM_WriteValueBoolean($hm, 'BOOST_MODE', true) === false) {
                $this->LogMessage('Boost konnte nicht an das Homematic-Gerät gesendet werden', KL_WARNING);
            }
            return;
        }
        $this->SetTimerInterval('BoostTimer', $minutes * 60 * 1000);
    }

    private function StopBoost(bool $timer = true): void
    {
        $wasOn = (bool) $this->GetValue('Boost');
        $this->WriteAttributeInteger('BoostUntil', 0);
        $this->WriteAttributeBoolean('DeviceBoostSeen', false);
        $this->SetValueIfChanged('Boost', false);
        if ($wasOn && $this->HMID() > 0) {
            $this->WriteAttributeBoolean('ForceWrite', true); // MANU_MODE beendet den Boost am Gerät
            // sofort senden, nicht erst nach der 5-min-Wiederholsperre (Stundenbudget und Duty Cycle gelten weiter)
            $this->WriteAttributeInteger('LastSendTime', 0);
        }
        if ($timer) {
            $this->SetTimerInterval('BoostTimer', 0);
        }
    }

    private function StartOverride(float $temp): void
    {
        $temp = $this->ClampTemp(round($temp * 2) / 2);
        $s = $this->GetSettings();
        $now = time();
        $duration = max(15, (int) $s['overrideMinutes']) * 60;
        $until = $now + $duration;
        if ((int) $s['overrideMode'] === 0 && (int) $this->GetValue('Betriebsart') === HZHelper::OP_AUTO) {
            $next = $this->NextSwitches($now, 1);
            $until = count($next) > 0 ? min($next[0]['ts'], $now + 24 * 3600) : $now + $duration;
        }
        $this->WriteAttributeFloat('OverrideTemp', $temp);
        $this->SetValue('OverrideBis', $until);
    }

    private function ClearOverride(): void
    {
        $this->SetValueIfChanged('OverrideBis', 0);
    }

    /** Externe Änderung am Thermostat erkennen, ohne das eigene Echo als Eingriff zu werten. */
    private function OnSetpointFeedback(float $value): void
    {
        $lastTime = $this->ReadAttributeInteger('LastWriteTime');
        if ($lastTime === 0 || time() - $lastTime < 10) {
            return;
        }
        if (time() - $this->ReadAttributeInteger('StartTime') < 300) {
            // Schonfrist nach dem Start: Gerätewerte gelten nicht als Drehen von Hand, unser Sollwert gewinnt
            $this->WriteAttributeBoolean('ForceWrite', true);
            $this->Update();
            return;
        }
        if (abs($value - $this->ReadAttributeFloat('LastWritten')) < 0.25) {
            return;
        }
        if (abs($value - $this->ReadAttributeFloat('PrevWritten')) < 0.25 && time() - $lastTime < 180) {
            return; // verspätetes Echo des vorherigen Werts
        }
        if ($this->GetValue('Fenster') || $this->GetValue('Boost')) {
            return;
        }
        // Fenster gerade geöffnet oder geschlossen (Verzögerung läuft noch): Das Thermostat senkt bei offenem Fenster
        // selbst ab bzw. stellt danach zurück. Das ist kein Drehen von Hand, unser Sollwert gilt weiter.
        if ($this->ReadWindowRaw() || time() - $this->ReadAttributeInteger('WindowRawTime') < 300 || $this->WindowOpenAtDevice()) {
            $this->SendDebug('Feedback', 'Änderung am Gerät wegen Fenster, kein Override: ' . $value, 0);
            return;
        }
        $cm = $this->HMVar('CONTROL_MODE');
        if ($cm > 0 && (int) GetValue($cm) !== 1) {
            // Gerät steht nicht auf Manu (eigenes Programm, Party): kein Handeingriff, zurück auf unseren Wert
            $this->WriteAttributeBoolean('ForceWrite', true);
            $this->Update();
            return;
        }
        $this->SendDebug('Feedback', 'Manuelle Änderung erkannt: ' . $value, 0);
        $this->StartOverride($value);
        $this->WriteAttributeInteger('DeviceOverrideTime', time());
        $this->WriteAttributeFloat('LastWritten', $value);
        $this->Update();
    }

    // ------------------------------------------------------------------ Schreiben

    // Funkbudget (Duty Cycle): Wiederholungen ohne neuen Sollwert höchstens alle 5 min,
    // höchstens 12 Wiederholungen und 30 Sendungen insgesamt je Stunde und Raum, Pause bei hoher Auslastung der CCU.
    private const REPEAT_SECONDS = 300;
    private const MAX_REPEATS_PER_HOUR = 12; // Wiederholungen ohne neuen Sollwert
    private const MAX_SENDS_PER_HOUR = 30;   // alle Sendungen zusammen (Schutz gegen Schleifen)

    private function WriteSetpoint(float $setpoint): void
    {
        $force = $this->ReadAttributeBoolean('ForceWrite');
        $now = time();
        // Abgleich alle 15 Minuten: Schreibvorgänge, die das Gerät nie bestätigt hat, erneut senden
        $sync = $now - $this->ReadAttributeInteger('LastSync') >= 15 * 60;
        if ($sync) {
            $this->WriteAttributeInteger('LastSync', $now);
        }
        $lastWrite = $this->ReadAttributeInteger('LastWriteTime');
        $changed = abs($this->ReadAttributeFloat('LastWritten') - $setpoint) >= 0.05;
        // Ohne neuen Sollwert nur wiederholen, wenn die letzte Sendung lange genug her ist (verzögerte Rückmeldungen)
        $repeatOk = $now - $this->ReadAttributeInteger('LastSendTime') >= self::REPEAT_SECONDS;

        // Wer müsste etwas bekommen?
        $jobs = [];
        $hm = $this->HMID();
        $hmSet = $this->HMVar('SET_TEMPERATURE');
        if ($hm > 0 && $hmSet > 0) {
            // Klassisches Homematic: MANU_MODE setzt Temperatur und Betriebsmodus Manu in einem Befehl,
            // damit das Gerät nicht nach seinem eigenen Wochenprogramm schaltet.
            $cm = $this->HMVar('CONTROL_MODE');
            $notManual = $cm > 0 && (int) GetValue($cm) !== 1;
            $differs = abs((float) GetValue($hmSet) - $setpoint) >= 0.05;
            $unconfirmed = $sync && $lastWrite > 0 && (int) IPS_GetVariable($hmSet)['VariableUpdated'] < $lastWrite;
            if ($changed || (($force || $differs || $notManual || $unconfirmed) && $repeatOk)) {
                $jobs[] = ['hm', $hm, $notManual ? ' (Gerät war nicht auf Manu)' : ''];
            }
        }
        foreach ($this->GetSetpointTargets() as $id) {
            $differs = abs((float) GetValue($id) - $setpoint) >= 0.05;
            $unconfirmed = $sync && $lastWrite > 0 && (int) IPS_GetVariable($id)['VariableUpdated'] < $lastWrite;
            if (($changed && $differs) || (($force || $differs || $unconfirmed) && $repeatOk)) {
                $jobs[] = ['var', $id, ''];
            }
        }

        if ($jobs) {
            $pause = $this->SendPauseReason(count($jobs), !$changed);
            if ($pause !== '') {
                $this->SendDebug('Funk', 'Senden verschoben: ' . $pause, 0);
                if ((string) $this->GetValue('Funkpause') === '') {
                    $this->LogMessage('Raum pausiert das Senden (Schutz Duty Cycle): ' . $pause, KL_WARNING);
                }
                $this->SetValueIfChanged('Funkpause', $pause);
                return; // nichts als erledigt markieren, beim nächsten Durchlauf erneut prüfen
            }
            $this->SetValueIfChanged('Funkpause', '');
            foreach ($jobs as [$type, $id, $note]) {
                if ($type === 'hm') {
                    $this->SendDebug('Homematic', 'MANU_MODE ' . $setpoint . $note, 0);
                    if (!function_exists('HM_WriteValueFloat') || @HM_WriteValueFloat($id, 'MANU_MODE', $setpoint) === false) {
                        $this->LogMessage('Solltemperatur konnte nicht an das Homematic-Gerät gesendet werden', KL_WARNING);
                    }
                } else {
                    $this->SendDebug('Funk', 'Sende an ' . $id . ': ' . $setpoint . ($force ? ' (fest)' : ''), 0);
                    if (@RequestAction($id, $setpoint) === false) {
                        $this->LogMessage('Solltemperatur konnte nicht an Variable ' . $id . ' gesendet werden', KL_WARNING);
                    }
                }
            }
            $this->NoteSends(count($jobs), !$changed);
            $this->WriteAttributeInteger('LastSendTime', $now);
        }
        if ($jobs || $changed) {
            if ($changed) {
                $this->WriteAttributeFloat('PrevWritten', $this->ReadAttributeFloat('LastWritten'));
            }
            $this->WriteAttributeFloat('LastWritten', $setpoint);
            $this->WriteAttributeInteger('LastWriteTime', $now);
        }
        if ($force && ($repeatOk || $jobs)) {
            $this->WriteAttributeBoolean('ForceWrite', false); // sonst bleibt das feste Senden vorgemerkt
        }
    }

    /** Grund für eine Sendepause oder leer: Stundenbudget erschöpft oder Duty Cycle der CCU zu hoch. */
    private function SendPauseReason(int $count, bool $repeat): string
    {
        $log = $this->RecentSends();
        if (count($log) + $count > self::MAX_SENDS_PER_HOUR) {
            return 'mehr als ' . self::MAX_SENDS_PER_HOUR . ' Sendungen in einer Stunde';
        }
        $repeats = count(array_filter($log, function ($e) {
            return $e[1];
        }));
        if ($repeat && $repeats + $count > self::MAX_REPEATS_PER_HOUR) {
            return 'mehr als ' . self::MAX_REPEATS_PER_HOUR . ' Wiederholungen in einer Stunde';
        }
        $s = $this->GetSettings();
        $duty = (float) ($s['dutyCycle'] ?? -1);
        $limit = (float) ($s['dutyCycleLimit'] ?? 80);
        if ($duty >= 0 && $duty >= $limit) {
            return 'Duty Cycle ' . round($duty) . ' %';
        }
        return '';
    }

    /** Sendungen der letzten Stunde: [Zeit, Wiederholung ja/nein]. */
    private function RecentSends(): array
    {
        $log = json_decode((string) $this->ReadAttributeString('SendLog'), true) ?: [];
        return array_values(array_filter($log, function ($e) {
            return is_array($e) && $e[0] > time() - 3600;
        }));
    }

    private function NoteSends(int $count, bool $repeat): void
    {
        $log = $this->RecentSends();
        for ($i = 0; $i < $count; $i++) {
            $log[] = [time(), $repeat];
        }
        $this->WriteAttributeString('SendLog', json_encode($log));
    }

    private function IsReadonlyBoostSwitch(): bool
    {
        $id = $this->ReadPropertyInteger('BoostSwitchID');
        return $id > 0 && IPS_VariableExists($id) && in_array(IPS_GetObject($id)['ObjectIdent'], self::READONLY_IDENTS, true);
    }

    private function WriteBoostSwitch(bool $on): void
    {
        $id = $this->ReadPropertyInteger('BoostSwitchID');
        if ($id > 0 && IPS_VariableExists($id) && !$this->IsReadonlyBoostSwitch() && (bool) GetValue($id) !== $on) {
            @RequestAction($id, $on);
        }
    }

    // ------------------------------------------------------------------ Wochenpläne

    private function EnsureSchedules(bool $reset): void
    {
        $this->EnsureSchedule('PlanNormal', 'Wochenplan normal', $reset, [
            [1, 31, [[5, 30, HZHelper::MODE_KOMFORT], [8, 0, HZHelper::MODE_ECO], [16, 30, HZHelper::MODE_KOMFORT], [22, 30, HZHelper::MODE_NACHT]]],
            [2, 32, [[7, 0, HZHelper::MODE_KOMFORT], [23, 0, HZHelper::MODE_NACHT]]],
            [3, 64, [[7, 30, HZHelper::MODE_KOMFORT], [22, 30, HZHelper::MODE_NACHT]]],
        ], 14);
        $this->EnsureSchedule('PlanFeiertag', 'Wochenplan Feiertag', $reset, [
            [1, 127, [[8, 0, HZHelper::MODE_KOMFORT], [23, 0, HZHelper::MODE_NACHT]]],
        ], 15);
    }

    /** Name einer Aktion im Wochenplan mit der Temperatur des Raums, z. B. "Komfort – 21,0 °C". */
    private function ActionLabel(int $mode): string
    {
        $ident = HZHelper::TEMP_IDENTS[$mode] ?? '';
        $vid = $ident !== '' ? @IPS_GetObjectIDByIdent($ident, $this->InstanceID) : false;
        return HZHelper::MODE_NAMES[$mode] . ($vid !== false ? ' – ' . HZHelper::FormatTemp((float) GetValue($vid)) : '');
    }

    private function PlanLabelKey(): string
    {
        $labels = [];
        for ($m = HZHelper::MODE_FROST; $m <= HZHelper::MODE_KOMFORT; $m++) {
            $labels[] = $this->ActionLabel($m);
        }
        return implode('|', $labels);
    }

    /** Aktionsnamen beider Wochenpläne nachziehen, wenn sich eine Modus-Temperatur geändert hat (nur Beschriftung, kein Funk). */
    private function UpdatePlanLabels(): void
    {
        $key = $this->PlanLabelKey();
        if ($key === $this->GetBuffer('PlanLabels')) {
            return;
        }
        $script = 'HZR_Update(' . $this->InstanceID . ');';
        foreach (['PlanNormal', 'PlanFeiertag'] as $planIdent) {
            $id = @IPS_GetObjectIDByIdent($planIdent, $this->InstanceID);
            if ($id === false) {
                continue;
            }
            for ($m = HZHelper::MODE_FROST; $m <= HZHelper::MODE_KOMFORT; $m++) {
                IPS_SetEventScheduleAction($id, $m, $this->ActionLabel($m), HZHelper::MODE_COLORS[$m], $script);
            }
        }
        $this->SetBuffer('PlanLabels', $key);
    }

    private function EnsureSchedule(string $ident, string $name, bool $reset, array $groups, int $position): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false && $reset) {
            IPS_DeleteEvent($id);
            $id = false;
        }
        $new = $id === false;
        if ($new) {
            $id = IPS_CreateEvent(2);
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, $ident);
            IPS_SetName($id, $name);
        }
        IPS_SetPosition($id, $position);
        // Aktionen bei jedem Start setzen, damit der Aufruf die richtige Instanz trifft
        $script = 'HZR_Update(' . $this->InstanceID . ');';
        for ($m = HZHelper::MODE_FROST; $m <= HZHelper::MODE_KOMFORT; $m++) {
            IPS_SetEventScheduleAction($id, $m, $this->ActionLabel($m), HZHelper::MODE_COLORS[$m], $script);
        }
        $this->SetBuffer('PlanLabels', $this->PlanLabelKey());
        if ($new) {
            foreach ($groups as [$groupID, $days, $points]) {
                IPS_SetEventScheduleGroup($id, $groupID, $days);
                // Schaltpunkt 00:00 mit dem Modus des Tagesendes, damit jeder Tag eindeutig startet
                $last = end($points);
                IPS_SetEventScheduleGroupPoint($id, $groupID, 1, 0, 0, 0, $last[2]);
                $pid = 2;
                foreach ($points as [$h, $min, $mode]) {
                    IPS_SetEventScheduleGroupPoint($id, $groupID, $pid++, $h, $min, 0, $mode);
                }
            }
            IPS_SetEventActive($id, true);
        }
        return $id;
    }

    /** Liefert die Schaltpunkte [Sekunde des Tages => Modus] eines Plans für einen Wochentag (1 = Mo). */
    private function GetPoints(string $ident, int $weekday): array
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id === false) {
            return [];
        }
        $event = IPS_GetEvent($id);
        $bit = 1 << ($weekday - 1);
        $points = [];
        foreach ($event['ScheduleGroups'] as $group) {
            if (($group['Days'] & $bit) === 0) {
                continue;
            }
            foreach ($group['Points'] as $p) {
                if (!isset(HZHelper::TEMP_IDENTS[(int) $p['ActionID']])) {
                    continue; // fremde Aktion (von Hand im Wochenplan angelegt): kein Heizmodus, überspringen
                }
                $sec = $p['Start']['Hour'] * 3600 + $p['Start']['Minute'] * 60 + $p['Start']['Second'];
                $points[$sec] = (int) $p['ActionID'];
            }
        }
        ksort($points);
        return $points;
    }

    /** Welcher Plan gilt an diesem Tag? */
    private function PlanForDay(int $ts): array
    {
        $holiday = $this->GetHolidayName($ts);
        if ($holiday !== '') {
            if ($this->GetValue('FeiertagWieSonntag')) {
                return ['ident' => 'PlanNormal', 'weekday' => 7, 'holiday' => $holiday];
            }
            return ['ident' => 'PlanFeiertag', 'weekday' => (int) date('N', $ts), 'holiday' => $holiday];
        }
        return ['ident' => 'PlanNormal', 'weekday' => (int) date('N', $ts), 'holiday' => ''];
    }

    /** Sekunden seit Mitternacht laut Uhrzeit (Wochenpläne schalten nach Uhrzeit, auch an Tagen mit 23 oder 25 Stunden). */
    private static function SecOfDay(int $ts): int
    {
        return (int) date('G', $ts) * 3600 + (int) date('i', $ts) * 60 + (int) date('s', $ts);
    }

    private function ModeAt(int $ts): array
    {
        $day = $this->PlanForDay($ts);
        $points = $this->GetPoints($day['ident'], $day['weekday']);
        $sec = self::SecOfDay($ts); // Uhrzeit wie im Wochenplan (auch an Tagen der Zeitumstellung richtig)
        $mode = null;
        foreach ($points as $start => $m) {
            if ($start <= $sec) {
                $mode = $m;
            }
        }
        if ($mode === null) {
            // Vor dem ersten Schaltpunkt gilt der letzte Modus des Vortags
            $prev = $this->PlanForDay(mktime(12, 0, 0, (int) date('n', $ts), (int) date('j', $ts) - 1, (int) date('Y', $ts)));
            $prevPoints = $this->GetPoints($prev['ident'], $prev['weekday']);
            $mode = count($prevPoints) > 0 ? end($prevPoints) : HZHelper::MODE_ECO;
        }
        return ['mode' => (int) $mode, 'holiday' => $day['holiday'], 'ident' => $day['ident']];
    }

    /** Die nächsten Moduswechsel laut Plan, inklusive Feiertagswechsel um Mitternacht. */
    private function NextSwitches(int $now, int $count): array
    {
        $candidates = [];
        for ($d = 0; $d <= 2; $d++) {
            [$y, $mo, $dd] = [(int) date('Y', $now), (int) date('n', $now), (int) date('j', $now) + $d];
            if ($d > 0) {
                $candidates[] = mktime(0, 0, 0, $mo, $dd, $y);
            }
            $plan = $this->PlanForDay(mktime(12, 0, 0, $mo, $dd, $y));
            foreach (array_keys($this->GetPoints($plan['ident'], $plan['weekday'])) as $sec) {
                // Schaltpunkt als Uhrzeit dieses Tages (nicht Mitternacht + Sekunden: an Tagen der Zeitumstellung 1 h daneben)
                $candidates[] = mktime(intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60, $mo, $dd, $y);
            }
        }
        sort($candidates);
        $current = $this->ModeAt($now)['mode'];
        $result = [];
        foreach (array_unique($candidates) as $ts) {
            if ($ts <= $now) {
                continue;
            }
            $at = $this->ModeAt($ts);
            if ($at['mode'] !== $current) {
                $result[] = ['ts' => $ts, 'mode' => $at['mode'], 'holiday' => $at['holiday']];
                $current = $at['mode'];
                if (count($result) >= $count) {
                    break;
                }
            }
        }
        return $result;
    }

    private function UpdateSchedulesActive(array $plan): void
    {
        $normal = @IPS_GetObjectIDByIdent('PlanNormal', $this->InstanceID);
        $holiday = @IPS_GetObjectIDByIdent('PlanFeiertag', $this->InstanceID);
        if ($normal === false || $holiday === false) {
            return;
        }
        $holidayActive = $plan['ident'] === 'PlanFeiertag';
        if (IPS_GetEvent($normal)['EventActive'] === $holidayActive) {
            IPS_SetEventActive($normal, !$holidayActive);
        }
        if (IPS_GetEvent($holiday)['EventActive'] !== $holidayActive) {
            IPS_SetEventActive($holiday, $holidayActive);
        }
    }

    /** Nur die nächste Schaltung, z. B. "22:00 → Nacht (19,0 °C)" oder "Mo 06:00 → Komfort (21,0 °C)". */
    private function NextSwitchText(): string
    {
        if ((int) $this->GetValue('Betriebsart') !== HZHelper::OP_AUTO) {
            return 'Plan pausiert (Betriebsart fest)';
        }
        $n = $this->NextSwitches(time(), 1);
        if (!$n) {
            return 'Keine in den nächsten 48 Stunden';
        }
        $n = $n[0];
        return $this->FormatNextWhen($n['ts']) . ' → ' . HZHelper::MODE_NAMES[$n['mode']]
            . ' (' . $this->ModeTempText($n['mode']) . ')' . ($n['holiday'] !== '' ? ', Feiertag' : '');
    }

    /** Heute nur Uhrzeit, an einem anderen Tag mit Wochentag. */
    private function FormatNextWhen(int $ts): string
    {
        if ($ts < mktime(0, 0, 0, (int) date('n'), (int) date('j') + 1)) {
            return date('H:i', $ts);
        }
        return self::DAY_SHORT[(int) date('N', $ts)] . ' ' . date('H:i', $ts);
    }

    // ------------------------------------------------------------------ Schaltprotokoll

    private const LOG_MAX = 50;   // gespeicherte Einträge
    private const LOG_SHOW = 20;  // angezeigte Einträge

    /** Hält tatsächliche Wechsel fest (Modus oder Soll geändert) und das feste Senden nach Neustart. */
    private function LogSwitch(int $mode, float $setpoint, string $reason): void
    {
        $log = json_decode((string) $this->ReadAttributeString('Log'), true) ?: [];
        $last = $log[0] ?? null;
        $changed = $last === null || (int) $last['m'] !== $mode || abs((float) $last['s'] - $setpoint) >= 0.05;
        $restart = $this->ReadAttributeBoolean('ForceWrite') && time() - $this->ReadAttributeInteger('StartTime') < 60;
        if (!$changed && !$restart) {
            return;
        }
        if ($restart) {
            $reason .= ', nach Start neu gesendet';
        }
        if ($last !== null && !$changed && strpos((string) $last['r'], 'nach Start neu') !== false && time() - (int) $last['t'] < 60) {
            return; // nicht doppelt protokollieren
        }
        array_unshift($log, ['t' => time(), 'm' => $mode, 's' => round($setpoint, 1), 'r' => $reason]);
        $log = array_slice($log, 0, self::LOG_MAX);
        $this->WriteAttributeString('Log', json_encode($log));
        $this->SetValueIfChanged('Protokoll', $this->LogHtml($log));
    }

    /** Ereignis ohne Moduswechsel ins Schaltprotokoll (z. B. Störung). */
    private function LogEvent(string $text): void
    {
        $log = json_decode((string) $this->ReadAttributeString('Log'), true) ?: [];
        array_unshift($log, ['t' => time(), 'm' => (int) $this->GetValue('AktiverModus'), 's' => round((float) $this->GetValue('Soll'), 1), 'r' => $text]);
        $log = array_slice($log, 0, self::LOG_MAX);
        $this->WriteAttributeString('Log', json_encode($log));
        $this->SetValueIfChanged('Protokoll', $this->LogHtml($log));
    }

    private function LogEntries(): array
    {
        $out = [];
        foreach (array_slice(json_decode((string) $this->ReadAttributeString('Log'), true) ?: [], 0, self::LOG_SHOW) as $e) {
            $out[] = [
                'when' => $this->FormatLogWhen((int) $e['t']),
                'mode' => (int) $e['m'],
                'temp' => HZHelper::FormatTemp((float) $e['s']),
                'reason' => (string) $e['r'],
            ];
        }
        return $out;
    }

    private function LogHtml(array $log): string
    {
        $rows = '';
        foreach ($this->LogEntries() as $e) {
            $color = sprintf('#%06X', HZHelper::MODE_COLORS[$e['mode']]);
            $rows .= '<tr><td style="padding:2px 12px 2px 0;white-space:nowrap">' . $e['when'] . '</td>'
                . '<td style="padding:2px 12px 2px 0;white-space:nowrap"><span style="display:inline-block;width:10px;height:10px;border-radius:5px;background:' . $color . '"></span> '
                . '<span style="color:' . $color . '">' . HZHelper::MODE_NAMES[$e['mode']] . '</span></td>'
                . '<td style="padding:2px 12px 2px 0;font-weight:600;white-space:nowrap">' . $e['temp'] . '</td>'
                . '<td style="padding:2px 0;opacity:.7">' . htmlspecialchars($e['reason']) . '</td></tr>';
        }
        return $rows === '' ? '<div>Noch keine Schaltungen</div>' : '<table style="border-collapse:collapse">' . $rows . '</table>';
    }

    private function FormatLogWhen(int $ts): string
    {
        if ($ts >= mktime(0, 0, 0)) {
            return 'heute ' . date('H:i', $ts);
        }
        return self::DAY_SHORT[(int) date('N', $ts)] . ' ' . date('d.m. H:i', $ts);
    }

    /** Welches Kachel-Design gilt: das eigene des Raums für dieses Gerät, sonst das der Zentrale für dieses Gerät. */
    private function EffectiveDesign(bool $mobile = false): int
    {
        $own = (int) $this->GetValue($mobile ? 'DesignHandy' : 'Design');
        $design = $own >= 0 ? $own : (int) ($this->GetSettings()[$mobile ? 'designMobile' : 'design'] ?? 0);
        return array_key_exists($design, HZHelper::DESIGNS) ? $design : 0;
    }

    /** Heutiger Plan als Abschnitte [von, bis, Modus] in Sekunden und die aktuelle Uhrzeit. */
    private function TodaySegments(): array
    {
        $now = time();
        $day = $this->PlanForDay($now);
        $points = $this->GetPoints($day['ident'], $day['weekday']);
        $segs = [];
        $starts = array_keys($points);
        if ($starts && $starts[0] > 0) {
            // vor dem ersten Schaltpunkt gilt noch der Modus vom Vortag (sonst fehlt der Anfang des Balkens)
            $segs[] = ['f' => 0, 't' => $starts[0], 'm' => $this->ModeAt(mktime(0, 0, 0))['mode']];
        }
        foreach ($starts as $i => $start) {
            $end = $starts[$i + 1] ?? 86400;
            $segs[] = ['f' => $start, 't' => $end, 'm' => $points[$start]];
        }
        return ['segs' => $segs, 'now' => intdiv(self::SecOfDay($now), 300) * 300]; // Jetzt-Marke in 5-min-Schritten
    }

    private function PlanRows(string $ident): array
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id === false) {
            return [];
        }
        $rows = [];
        $groups = IPS_GetEvent($id)['ScheduleGroups'];
        usort($groups, function ($a, $b) {
            return $a['ID'] <=> $b['ID'];
        });
        foreach ($groups as $group) {
            $points = [];
            foreach ($group['Points'] as $p) {
                if (!isset(HZHelper::TEMP_IDENTS[(int) $p['ActionID']])) {
                    continue; // fremde Aktion: nicht anzeigen
                }
                $points[$p['Start']['Hour'] * 3600 + $p['Start']['Minute'] * 60 + $p['Start']['Second']] = (int) $p['ActionID'];
            }
            if (count($points) === 0) {
                continue;
            }
            ksort($points);
            $starts = array_keys($points);
            $segs = [];
            if ($starts[0] > 0) {
                $segs[] = ['f' => 0, 't' => $starts[0], 'm' => end($points)];
            }
            foreach ($starts as $i => $start) {
                $segs[] = ['f' => $start, 't' => $starts[$i + 1] ?? 86400, 'm' => $points[$start]];
            }
            $rows[] = ['day' => $ident === 'PlanFeiertag' ? 'Feiertag' : $this->DaysLabel((int) $group['Days']), 'segs' => $segs];
        }
        return $rows;
    }

    private function DaysLabel(int $days): string
    {
        if ($days === 127) {
            return 'Alle Tage';
        }
        $list = [];
        for ($d = 1; $d <= 7; $d++) {
            if ($days & (1 << ($d - 1))) {
                $list[] = $d;
            }
        }
        if (count($list) > 2 && end($list) - $list[0] === count($list) - 1) {
            return self::DAY_SHORT[$list[0]] . '–' . self::DAY_SHORT[end($list)];
        }
        return implode(', ', array_map(function ($d) {
            return self::DAY_SHORT[$d];
        }, $list));
    }

    // ------------------------------------------------------------------ Anzeige

    private function UpdateHidden(): void
    {
        $map = [
            'Ist'     => ['Ist'],
            'Feuchte' => ['Luftfeuchte'],
            'Soll'    => ['Soll'],
            'Ventil'  => ['Ventil'],
            'Fenster' => ['Fenster'],
            'Plaene'  => ['PlanNormal', 'PlanFeiertag'],
            'Next'    => ['NaechsteSchaltungen'],
            'Protokoll' => ['Protokoll'],
            'Temps'   => array_merge(array_values(HZHelper::TEMP_IDENTS), ['FeiertagWieSonntag', 'Design', 'DesignHandy', 'PushAktiv']),
            'Stoerung' => ['Stoerung'],
            'Funkpause' => ['Funkpause'],
            'Override' => ['OverrideBis'],
        ];
        $show = $this->GetShowEffective();
        $show['Feuchte'] = $show['Feuchte'] && $this->GetHumidityID() > 0; // ohne Quelle nichts anzeigen
        $show['Funkpause'] = $show['Stoerung'] && (string) $this->GetValue('Funkpause') !== ''; // nur bei aktiver Pause
        // Sammelschalter "Einstellungen": blendet auch alle anderen Anzeige-Schalter aus
        foreach (array_keys(HZHelper::SHOW_ITEMS) as $key) {
            if ($key !== 'Temps') {
                $map['Switch_' . $key] = ['Anzeige_' . $key];
                $show['Switch_' . $key] = $show['Temps'];
            }
        }
        foreach ($map as $key => $idents) {
            $hidden = !$show[$key];
            foreach ($idents as $ident) {
                $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
                if ($id !== false && IPS_GetObject($id)['ObjectIsHidden'] !== $hidden) {
                    IPS_SetHidden($id, $hidden);
                }
            }
        }
    }

    /** Zustand der Anzeige-Schalter des Raums. Die Schalter selbst bleiben immer sichtbar. */
    private function GetShowEffective(): array
    {
        $result = [];
        foreach (array_keys(HZHelper::SHOW_ITEMS) as $key) {
            $result[$key] = (bool) $this->GetValue('Anzeige_' . $key);
        }
        return $result;
    }

    private function BuildTileState(): array
    {
        $mode = (int) $this->GetValue('AktiverModus');
        $humidityID = $this->GetHumidityID();
        $settings = $this->GetSettings();
        $show = $this->GetShowEffective();
        $next = $this->NextSwitchText();
        $temps = [];
        foreach (HZHelper::TEMP_IDENTS as $m => $ident) {
            $temps[] = ['mode' => $m, 'value' => (float) $this->GetValue($ident)];
        }
        $op = (int) $this->GetValue('Betriebsart');
        $override = (int) $this->GetValue('OverrideBis') > time();
        $windowSince = $this->ReadAttributeInteger('WindowSince');

        return [
            'name'        => IPS_GetName($this->InstanceID),
            'mode'        => $mode,
            'modes'       => HZHelper::MODE_NAMES,
            'colors'      => array_map(function ($c) {
                return sprintf('#%06X', $c);
            }, HZHelper::MODE_COLORS),
            'ist'         => (float) $this->GetValue('Ist'),
            'humidity'    => ($humidityID > 0 && IPS_VariableExists($humidityID)) ? (float) GetValue($humidityID) : null,
            'soll'        => (float) $this->GetValue('Soll'),
            'valves'      => $this->ReadValves(),
            'valve'       => (string) $this->GetValue('Ventil'),
            'window'      => (bool) $this->GetValue('Fenster'),
            'windowSince' => $windowSince > 0 ? date('H:i', $windowSince) : '',
            'reason'      => (string) $this->GetValue('Grund'),
            'status'      => (string) $this->GetValue('Status'),
            'op'          => $op,
            'boost'       => (bool) $this->GetValue('Boost'),
            'canReset'    => $op !== HZHelper::OP_AUTO || $override || $this->GetValue('Boost'),
            'show'        => $show,
            'showLabels'  => HZHelper::SHOW_ITEMS,
            'next'        => $next,
            'planned'     => $op === HZHelper::OP_AUTO,
            'plans'       => ['normal' => $this->PlanRows('PlanNormal'), 'feiertag' => $this->PlanRows('PlanFeiertag')],
            'likeSunday'  => (bool) $this->GetValue('FeiertagWieSonntag'),
            'temps'       => $temps,
            'boostMinutes' => (int) $settings['boostMinutes'],
            'nextHoliday' => (string) $settings['nextHoliday'],
            'fault'       => $this->HasFault() ? (string) $this->GetValue('Stoerung') : '',
            'log'         => $this->LogEntries(),
            'design'      => $this->EffectiveDesign(false),
            'designMobile' => $this->EffectiveDesign(true),
            'designs'     => HZHelper::DESIGNS,
            'designSet'   => (int) $this->GetValue('Design'),
            'designSetMobile' => (int) $this->GetValue('DesignHandy'),
            'id'          => $this->InstanceID,
            'debug'       => $this->ReadPropertyBoolean('TileDebug'),
            'today'       => $this->TodaySegments(),
            'nextShort'   => (string) $this->GetValue('NaechsteSchaltungen'),
        ];
    }

    private function UpdateTile(): void
    {
        $state = $this->BuildTileState();
        $this->SendDebug('Kachel', 'Design PC ' . $state['design'] . ($state['designSet'] >= 0 ? ' (im Raum fest)' : ' (wie Zentrale)')
            . ', Handy ' . $state['designMobile'] . ($state['designSetMobile'] >= 0 ? ' (im Raum fest)' : ' (wie Zentrale)'), 0);
        $json = json_encode($state);
        if ($json === $this->GetBuffer('LastTile')) {
            return; // unverändert: nichts an die Kacheln senden
        }
        $this->SetBuffer('LastTile', $json);
        $this->UpdateVisualizationValue($json);
    }

    // ------------------------------------------------------------------ Hilfsfunktionen

    private function ModeTempText(int $mode): string
    {
        if ($mode === HZHelper::MODE_AUS) {
            return 'Aus';
        }
        if ($mode === HZHelper::MODE_BOOST) {
            return 'Boost';
        }
        return HZHelper::FormatTemp((float) $this->GetValue(HZHelper::TEMP_IDENTS[$mode]));
    }

    private function FormatWhen(int $ts): string
    {
        if ($ts < mktime(0, 0, 0, (int) date('n'), (int) date('j') + 1)) {
            return date('H:i', $ts);
        }
        if ($ts < mktime(0, 0, 0, (int) date('n'), (int) date('j') + 2)) {
            return 'morgen ' . date('H:i', $ts);
        }
        return self::DAY_SHORT[(int) date('N', $ts)] . ' ' . date('H:i', $ts);
    }

    private function ClampTemp(float $value): float
    {
        return max(5.0, min(30.0, $value));
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    /**
     * Ist die Instanz geladen? Nach einem Modul-Update oder beim Neustart lädt Symcon die Instanzen neu; ein Timer,
     * der genau dann fällt, fände Eigenschaften und Puffer noch nicht („InstanceInterface is not available“).
     * Dann diesen Durchlauf auslassen, der nächste kommt gleich.
     */
    private function IsLoaded(): bool
    {
        $p = @IPS_GetProperty($this->InstanceID, 'CentralID');
        return $p !== false && $p !== null;
    }
}
