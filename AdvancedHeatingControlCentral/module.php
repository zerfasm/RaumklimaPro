<?php

/*
 * AdvancedHeatingControlCentral for IP-Symcon
 *
 * SPDX-License-Identifier: EUPL-1.2
 * Part of a modified version of AdvancedHeatingControl, Copyright (c) 2026 mwlf01.
 * Added 2026-12 (see CHANGES.md). Licensed under the EUPL, Version 1.2.
 *
 * Holds the presence variable once for the whole house and forwards
 * presence changes to every AdvancedHeatingControl room instance.
 */

declare(strict_types=1);

class AdvancedHeatingControlCentral extends IPSModule
{
    private const ROOM_MODULE_ID = '{B5D41672-B6FF-5A3B-A6E2-11A1DBDAF0F3}';

    private const STATUS_ACTIVE = 102;
    private const STATUS_NO_PRESENCE = 104;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('PresenceVariableID', 0);
        $this->RegisterPropertyBoolean('PresenceInverted', false);
        $this->RegisterPropertyInteger('AbsenceDelay', 15);

        $this->RegisterTimer('AbsenceTimer', 0, 'AHCC_AbsenceTimerElapsed($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $isNew = !@$this->GetIDForIdent('Presence');
        $options = json_encode([
            ['Value' => false, 'Caption' => $this->Translate('Nobody at home'), 'IconActive' => false, 'IconValue' => '', 'ColorActive' => true, 'ColorValue' => 0x03A9F4],
            ['Value' => true, 'Caption' => $this->Translate('At home'), 'IconActive' => false, 'IconValue' => '', 'ColorActive' => true, 'ColorValue' => 0x4CAF50]
        ]);
        $this->MaintainVariable('Presence', $this->Translate('Somebody at home'), VARIABLETYPE_BOOLEAN, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'ICON' => 'house-user',
            'OPTIONS' => $options
        ], 1, true);
        if ($isNew) {
            SetValue($this->GetIDForIdent('Presence'), true);
        }

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        $presenceID = $this->ReadPropertyInteger('PresenceVariableID');
        if ($presenceID <= 0 || !@IPS_VariableExists($presenceID)) {
            $this->SetTimerInterval('AbsenceTimer', 0);
            $this->SetStatus(self::STATUS_NO_PRESENCE);
            return;
        }
        $this->RegisterMessage($presenceID, VM_UPDATE);
        $this->SetStatus(self::STATUS_ACTIVE);
        $this->evaluate(true);
    }

    public function GetConfigurationForm(): string
    {
        return json_encode([
            'elements' => [
                [
                    'type' => 'Label',
                    'caption' => 'The presence variable is stored here once. All Advanced Heating Control rooms with "Use presence" switch to the away temperature when nobody is at home and back when somebody returns.'
                ],
                [
                    'type' => 'SelectVariable',
                    'name' => 'PresenceVariableID',
                    'caption' => 'Presence Variable',
                    'validVariableTypes' => [VARIABLETYPE_BOOLEAN, VARIABLETYPE_INTEGER]
                ],
                [
                    'type' => 'CheckBox',
                    'name' => 'PresenceInverted',
                    'caption' => 'Variable is TRUE when nobody is at home (inverted)'
                ],
                [
                    'type' => 'NumberSpinner',
                    'name' => 'AbsenceDelay',
                    'caption' => 'Absence delay',
                    'suffix' => 'min',
                    'minimum' => 0,
                    'maximum' => 240
                ]
            ],
            'status' => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Module is active'],
                ['code' => 104, 'icon' => 'inactive', 'caption' => 'No presence variable selected']
            ]
        ]);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE && $SenderID === $this->ReadPropertyInteger('PresenceVariableID')) {
            $this->evaluate(false);
        }
    }

    /**
     * Timer callback: absence delay elapsed
     */
    public function AbsenceTimerElapsed(): void
    {
        $this->SetTimerInterval('AbsenceTimer', 0);
        if (!$this->readRawPresence()) {
            $this->setPresence(false);
        }
    }

    /**
     * @return bool True if somebody is at home (after the absence delay)
     */
    public function GetPresence(): bool
    {
        return (bool)GetValue($this->GetIDForIdent('Presence'));
    }

    private function readRawPresence(): bool
    {
        $presenceID = $this->ReadPropertyInteger('PresenceVariableID');
        if ($presenceID <= 0 || !@IPS_VariableExists($presenceID)) {
            return true;
        }
        $value = (bool)GetValue($presenceID);
        return $this->ReadPropertyBoolean('PresenceInverted') ? !$value : $value;
    }

    private function evaluate(bool $immediate): void
    {
        if ($this->readRawPresence()) {
            // Arrival always takes effect immediately
            $this->SetTimerInterval('AbsenceTimer', 0);
            $this->setPresence(true);
            return;
        }
        if (!$this->GetPresence()) {
            return;
        }
        $delay = $this->ReadPropertyInteger('AbsenceDelay');
        if ($delay > 0 && !$immediate) {
            $this->SetTimerInterval('AbsenceTimer', $delay * 60 * 1000);
        } else {
            $this->setPresence(false);
        }
    }

    private function setPresence(bool $present): void
    {
        if ($this->GetPresence() === $present) {
            return;
        }
        SetValue($this->GetIDForIdent('Presence'), $present);
        foreach (IPS_GetInstanceListByModuleID(self::ROOM_MODULE_ID) as $roomID) {
            try {
                AHC_SetPresence($roomID, $present);
            } catch (Throwable $e) {
                $this->LogMessage('SetPresence failed for #' . $roomID . ': ' . $e->getMessage(), KL_WARNING);
            }
        }
    }
}
