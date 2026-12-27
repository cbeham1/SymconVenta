<?php

declare(strict_types=1);

/**
 * Venta Automation – runs the humidifiers only in the heating season (when ventilation brings dry air into the house).
 *
 * Heating season = heating in winter mode (optional) AND 24 h mean of the outdoor temperature below "start" (ends above
 * "end") AND ventilation running (optional). Then: day -> automatic mode with target day, night -> sleep mode with target
 * night; nobody at home (optional) or outside the season -> off. Each device decides itself about mould protection,
 * manual priority and its own automation switch (VENTA_ApplyAutomation).
 * 1.29: every humidifier can have its own values (target day/night, mould protection limit, lead time before the night,
 * night mode, target limit in frost) - columns of the device list, 0 = general value of this instance.
 */
class VentaAutomation extends IPSModule
{
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const HUMIDIFIER_GUID = '{441260F2-692F-42DC-8E58-635EAD4615C1}';
    private const DEHUMIDIFIER_GUID = '{4EB72E04-B9DD-4228-A16E-B42059465F51}';
    private const MODE_AUTOMATIC = 1;
    private const MODE_SLEEP = 2;
    // Ident => [caption, profile, default, position]
    private const SETTINGS = [
        'TargetDay'        => ['Target humidity day', 'VENTAA.Target', 45, 10],
        'TargetNight'      => ['Target humidity night', 'VENTAA.Target', 50, 11],
        'SeasonStart'      => ['Heating season below (outdoor 24 h mean)', 'VENTAA.Temperature', 10, 12],
        'SeasonEnd'        => ['Heating season ends above', 'VENTAA.Temperature', 14, 13],
        'HumidityOff'      => ['Off from room humidity (mould protection)', 'VENTAA.HumidityOff', 60, 14],
        'DehumidifyTarget' => ['Dehumidifiers: on above', 'VENTAA.HumidityOff', 60, 15]
    ];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Devices', '[]');
        $this->RegisterPropertyInteger('HeatingSeasonVariable', 0);
        $this->RegisterPropertyBoolean('HeatingWinterValue', false);
        $this->RegisterPropertyInteger('OutdoorTemperatureVariable', 0);
        $this->RegisterPropertyInteger('VentilationVariable', 0);
        $this->RegisterPropertyFloat('VentilationThreshold', 15.0);
        $this->RegisterPropertyInteger('PresenceVariable', 0);
        $this->RegisterPropertyInteger('DayNightVariable', 0);
        $this->RegisterPropertyBoolean('DayValue', true);
        // 1.21: day/night by the switching times DayStart/NightStart (also used when no day/night variable is set)
        $this->RegisterPropertyBoolean('DayNightByTime', false);
        $this->RegisterPropertyInteger('UpdateInterval', 120);
        $this->RegisterPropertyInteger('TileTheme', 0);
        $this->RegisterPropertyBoolean('DehumidifyInHeatingSeason', false);
        // 1.29: below this outdoor 24 h mean the frost target of a device applies
        $this->RegisterPropertyFloat('FrostTemperature', 0.0);

        $this->RegisterAttributeBoolean('Season', false);

        $this->RegisterTimer('Update', 0, 'VENTAA_Update($_IPS[\'TARGET\']);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->RegisterProfiles();
        $this->RegisterVariableBoolean('Active', $this->Translate('Automation'), '~Switch', 1);
        $this->EnableAction('Active');
        $this->RegisterVariableBoolean('HeatingSeason', $this->Translate('Heating season'), 'VENTAA.Season', 2);
        $this->RegisterVariableFloat('Outdoor24h', $this->Translate('Outdoor temperature 24 h mean'), '~Temperature', 3);
        $this->RegisterVariableString('Reason', $this->Translate('Reason'), '', 4);
        // 1.22: standby is per device now (Venta Humidifier), the central switch of 1.21 is removed
        if (@$this->GetIDForIdent('Standby') !== false) {
            $this->UnregisterVariable('Standby');
        }
        foreach (['DayStart' => ['Day starts at', 7, 16], 'NightStart' => ['Night starts at', 21, 17]] as $ident => [$caption, $hour, $position]) {
            $new = @$this->GetIDForIdent($ident) === false;
            $this->RegisterVariableInteger($ident, $this->Translate($caption), '~UnixTimestampTime', $position);
            $this->EnableAction($ident);
            if ($new) {
                $this->SetValue($ident, mktime($hour, 0, 0));
            }
        }
        foreach (self::SETTINGS as $ident => [$caption, $profile, $default, $position]) {
            $new = @$this->GetIDForIdent($ident) === false;
            $this->RegisterVariableInteger($ident, $this->Translate($caption), $profile, $position);
            $this->EnableAction($ident);
            if ($new) {
                $this->SetValue($ident, $default);
            }
        }
        $this->SetTimerInterval('Update', max(30, $this->ReadPropertyInteger('UpdateInterval')) * 1000);
        // main tile: follow the state variables of the devices
        foreach ($this->GetMessageList() as $sender => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($sender, $message);
            }
        }
        foreach ($this->DeviceIDs() as $id) {
            foreach (['Online', 'Mode', 'Status', 'RoomHumidity', 'Power', 'Humidity', 'TankFull'] as $ident) {
                $vid = @IPS_GetObjectIDByIdent($ident, $id);
                if ($vid !== false) {
                    $this->RegisterMessage($vid, VM_UPDATE);
                }
            }
        }
        $this->SetStatus(IS_ACTIVE);
        $this->UpdateTile($this->Conditions());
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        // at most every 3 seconds
        if ($Message === VM_UPDATE && microtime(true) - (float) $this->GetBuffer('TileUpdate') >= 3) {
            $this->SetBuffer('TileUpdate', (string) microtime(true));
            $this->UpdateTile($this->Conditions());
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $missing = IPS_GetKernelRunlevel() === KR_READY ? $this->UnloggedHistoryVariables() : [];
        array_splice($form['actions'], 1, 0, [
            ['type' => 'Label', 'name' => 'HistoryHint', 'caption' => $this->HistoryHint()],
            ['type'       => 'Button', 'name' => 'HistoryLoggingButton', 'caption' => 'Switch on logging for the chart variables',
                'visible' => $missing !== [],
                'confirm' => 'Switch on logging in the archive for the listed variables? The history starts from then on.',
                'onClick' => 'VENTAA_EnableHistoryLogging($id);']
        ]);
        return json_encode($form);
    }

    public function GetVisualizationTile(): string
    {
        $json = json_encode($this->TileData($this->Conditions()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        return str_replace('/*__DATA__*/null', $json, (string) file_get_contents(__DIR__ . '/tile.html'));
    }

    public function RequestAction($Ident, $Value): void
    {
        if ($Ident === 'DeviceMode') {
            // quick operation from the main tile: {"id": instance, "mode": 0..5} (dehumidifier: 0 off, 1 on)
            $v = json_decode((string) $Value, true);
            $id = (int) ($v['id'] ?? 0);
            if (in_array($id, $this->DeviceIDs(), true)) {
                if ($this->IsDehumidifier($id)) {
                    VENTAD_SetPower($id, (int) ($v['mode'] ?? 0) > 0);
                } else {
                    VENTA_SetMode($id, (int) ($v['mode'] ?? 0));
                }
            }
            $this->UpdateTile($this->Conditions());
            return;
        }
        if ($Ident === 'Active') {
            $this->SetValue($Ident, (bool) $Value);
        } elseif ($Ident === 'DayStart' || $Ident === 'NightStart') {
            $this->SetValue($Ident, (int) $Value);
        } elseif (isset(self::SETTINGS[$Ident])) {
            $this->SetValue($Ident, (int) $Value);
        } else {
            throw new Exception('Invalid Ident');
        }
        $this->Update();
    }

    /** Evaluates the conditions and passes the result to all devices. */
    public function Update(): bool
    {
        $c = $this->Conditions();
        $this->WriteAttributeBoolean('Season', $c['tempOk'] && $c['winter']);
        $this->SetValue('HeatingSeason', $c['season']);
        if ($c['outdoor'] !== null) {
            $this->SetValue('Outdoor24h', $c['outdoor']);
        }
        $mode = 0;
        if (!$c['season']) {
            $missing = array_filter([$c['winter'] ? '' : $this->Translate('heating in summer mode'), $c['tempOk'] ? '' : $this->Translate('too warm outside'),
                $c['ventilation'] ? '' : $this->Translate('ventilation off')]);
            $reason = $this->Translate('No heating season') . ($missing === [] ? '' : ' (' . implode(', ', $missing) . ')');
        } elseif (!$c['presence']) {
            $reason = $this->Translate('Nobody at home');
        } else {
            $mode = $c['day'] ? 1 : 2;
            $reason = sprintf($this->Translate($c['day'] ? 'Day: automatic mode %d %%' : 'Night: sleep mode %d %%'), $c['target']);
        }
        $this->SetValue('Reason', $this->GetValue('Active') ? $reason : $this->Translate('Automation off – devices are not switched'));
        $state = json_encode(['season' => $c['season'], 'mode' => $mode, 'target' => $c['target'], 'humidityOff' => $this->GetValue('HumidityOff'), 'reason' => $reason]);
        $dehumidify = $this->ReadPropertyBoolean('DehumidifyInHeatingSeason') || !$c['season'];
        $dehumState = json_encode(['season' => $c['season'], 'dehumidify' => $dehumidify, 'target' => (int) $this->GetValue('DehumidifyTarget'),
            'reason'                        => $dehumidify ? '' : $this->Translate('Heating season – dehumidifiers paused')]);
        foreach ($this->DeviceIDs() as $id) {
            $dehum = $this->IsDehumidifier($id);
            if (!$this->GetValue('Active')) {
                // only report the season (offline notifications), do not switch
                $off = json_encode(['season' => $c['season'], 'mode' => -1]);
                $dehum ? VENTAD_ApplyAutomation($id, $off) : VENTA_ApplyAutomation($id, $off);
            } elseif ($dehum) {
                VENTAD_ApplyAutomation($id, $dehumState);
            } else {
                // 1.29: own values of the device; outside the season or with nobody at home it stays off like all others
                $plan = $this->DevicePlan($id, $c);
                VENTA_ApplyAutomation($id, $mode === 0 ? $state : json_encode(['season' => $c['season']] + $plan));
            }
        }
        $this->UpdateTile($c);
        return true;
    }

    /**
     * 1.24: switches logging on for the chart variables. Only called by the user via the button in the configuration
     * form (with confirmation dialog) - never automatically.
     */
    public function EnableHistoryLogging(): int
    {
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        if ($archives === []) {
            echo $this->Translate('No archive instance found.');
            return 0;
        }
        $missing = $this->UnloggedHistoryVariables();
        foreach ($missing as $vid) {
            AC_SetLoggingStatus($archives[0], $vid, true);
        }
        if ($missing !== []) {
            // 1.29: there is no AC_ApplyChanges(), the archive instance itself has to be applied
            IPS_ApplyChanges($archives[0]);
        }
        $this->SetBuffer('History2', '');
        $this->UpdateFormField('HistoryHint', 'caption', $this->HistoryHint());
        $this->UpdateFormField('HistoryLoggingButton', 'visible', false);
        echo sprintf($this->Translate('Logging switched on for %d variable(s).'), count($missing));
        return count($missing);
    }

    /** 1.29: row of a device in the device list (own values). */
    private function DeviceRow(int $id): array
    {
        foreach (json_decode($this->ReadPropertyString('Devices'), true) ?: [] as $row) {
            if ((int) ($row['InstanceID'] ?? 0) === $id) {
                return $row;
            }
        }
        return [];
    }

    /**
     * 1.29: mode, target, mould protection limit and reason for one humidifier. Own values of the device list have
     * priority, 0 or missing = general value. In the lead time before the night the device already runs with the night
     * target in automatic mode (only with switching times). In frost the target is limited to the frost target.
     */
    private function DevicePlan(int $id, array $c): array
    {
        $row = $this->DeviceRow($id);
        $own = fn (string $key, int $general, int $min, int $max): int => (int) ($row[$key] ?? 0) > 0 ? max($min, min($max, (int) $row[$key])) : $general;
        $lead = $c['byTime'] && $c['day'] && $c['toNight'] <= (int) ($row['LeadTime'] ?? 0);
        $target = $c['day'] && !$lead
            ? $own('TargetDay', (int) $this->GetValueOr('TargetDay', 45), 30, 70)
            : $own('TargetNight', (int) $this->GetValueOr('TargetNight', 50), 30, 70);
        $frost = $own('FrostTarget', 0, 30, 70);
        $limited = $frost > 0 && $frost < $target && $c['outdoor'] !== null && $c['outdoor'] < $this->ReadPropertyFloat('FrostTemperature');
        if ($limited) {
            $target = $frost;
        }
        if ($c['day']) {
            $mode = self::MODE_AUTOMATIC;
            $reason = sprintf($this->Translate($lead ? 'Lead time before the night: automatic mode %d %%' : 'Day: automatic mode %d %%'), $target);
        } else {
            $mode = (int) ($row['NightMode'] ?? self::MODE_SLEEP);
            $mode = $mode >= self::MODE_AUTOMATIC && $mode <= 5 ? $mode : self::MODE_SLEEP;
            if ($mode > self::MODE_SLEEP) {
                $reason = sprintf($this->Translate('Night: level %d up to %d %%'), $mode - 2, $target);
            } else {
                $reason = sprintf($this->Translate($mode === self::MODE_SLEEP ? 'Night: sleep mode %d %%' : 'Night: automatic mode %d %%'), $target);
            }
        }
        return ['mode' => $mode, 'target' => $target, 'humidityOff' => $own('HumidityOff', (int) $this->GetValueOr('HumidityOff', 60), 40, 80),
            'reason'   => $reason . ($limited ? ' (' . $this->Translate('limited in frost') . ')' : '')];
    }

    private function DeviceIDs(): array
    {
        $ids = [];
        foreach (json_decode($this->ReadPropertyString('Devices'), true) ?: [] as $row) {
            $id = (int) ($row['InstanceID'] ?? 0);
            if ($id > 0 && IPS_InstanceExists($id) && in_array(IPS_GetInstance($id)['ModuleInfo']['ModuleID'], [self::HUMIDIFIER_GUID, self::DEHUMIDIFIER_GUID], true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    private function IsDehumidifier(int $id): bool
    {
        return IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === self::DEHUMIDIFIER_GUID;
    }

    /** Short state of all devices for the main tile. */
    private function DeviceStates(array $c): array
    {
        $list = [];
        foreach ($this->DeviceIDs() as $id) {
            $dehum = $this->IsDehumidifier($id);
            // devices may be reloading (module update, kernel start) -> skip their state instead of warnings
            if (IPS_GetKernelRunlevel() !== KR_READY || IPS_GetInstance($id)['InstanceStatus'] < IS_ACTIVE) {
                $s = [];
            } else {
                try {
                    $s = json_decode((string) @($dehum ? VENTAD_GetState($id) : VENTA_GetState($id)), true) ?: [];
                } catch (Throwable $e) {
                    $s = [];
                }
            }
            $s['id'] = $id;
            $s['dehum'] = $dehum;
            // 1.12: current room humidity from the room sensor (priority), humidity at the device separately
            $sensor = (int) @IPS_GetProperty($id, $dehum ? 'HumidityVariable' : 'RoomHumidityVariable');
            $s['room'] = $sensor > 0 && IPS_VariableExists($sensor) ? round((float) GetValue($sensor), 1) : ($s['humidity'] ?? null);
            $device = @IPS_GetObjectIDByIdent('DeviceHumidity', $id);
            $s['device'] = !$dehum && $device !== false && !empty($s['online']) ? GetValue($device) : null;
            $s['name'] = IPS_GetName($id);
            $s['target'] = $dehum ? 0 : $this->DevicePlan($id, $c)['target'];
            if ($dehum) {
                $s['kindText'] = $this->Translate('Dehumidifier');
                $s['mode'] = !empty($s['on']) ? 1 : 0;
            }
            $list[] = $s;
        }
        return $list;
    }

    /**
     * 1.11/1.12: humidity of the last 24 h per device (5-minute averages from the archive) for the charts in the main tile.
     * r = room: the room sensor configured at the device (priority), otherwise the room humidity variable of the device;
     * d = humidity measured at the device. Cached for 5 minutes.
     * 1.24: only variables that are already logged are used - logging is owned by the user and is never switched on
     * automatically (see EnableHistoryLogging, button with confirmation in the configuration form).
     */
    private function History(): array
    {
        $cache = json_decode($this->GetBuffer('History2'), true);
        if (is_array($cache) && time() - (int) ($cache['time'] ?? 0) < 300) {
            return $cache['series'];
        }
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        if ($archives === [] || IPS_GetKernelRunlevel() !== KR_READY) {
            return [];
        }
        $archive = $archives[0];
        $series = [];
        foreach ($this->HistoryCandidates() as $id => $vars) {
            $room = 0;
            foreach ($vars['r'] as $vid) {
                if (@AC_GetLoggingStatus($archive, $vid)) {
                    $room = $vid;
                    break;
                }
            }
            $device = $vars['d'] > 0 && @AC_GetLoggingStatus($archive, $vars['d']) ? $vars['d'] : 0;
            $series[(string) $id] = ['r' => $this->Points($archive, $room), 'd' => $this->Points($archive, $device)];
        }
        $this->SetBuffer('History2', json_encode(['time' => time(), 'series' => $series]));
        return $series;
    }

    /** Variables that can be shown in the charts per device: r = room candidates in order of priority, d = device humidity. */
    private function HistoryCandidates(): array
    {
        $list = [];
        foreach ($this->DeviceIDs() as $id) {
            $dehum = $this->IsDehumidifier($id);
            $room = [];
            $sensor = (int) @IPS_GetProperty($id, $dehum ? 'HumidityVariable' : 'RoomHumidityVariable');
            if ($sensor > 0 && IPS_VariableExists($sensor)) {
                $room[] = $sensor;
            }
            $own = @IPS_GetObjectIDByIdent($dehum ? 'Humidity' : 'RoomHumidity', $id);
            if ($own !== false && IPS_VariableExists($own)) {
                $room[] = $own;
            }
            $device = $dehum ? false : @IPS_GetObjectIDByIdent('DeviceHumidity', $id);
            $list[$id] = ['r' => $room, 'd' => $device === false ? 0 : (int) $device];
        }
        return $list;
    }

    /** Variables for the charts that are not logged yet (for the hint and the button in the configuration form). */
    private function UnloggedHistoryVariables(): array
    {
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        if ($archives === []) {
            return [];
        }
        $missing = [];
        foreach ($this->HistoryCandidates() as $vars) {
            // room: only the variable with the highest priority (the one that would be charted)
            foreach (array_merge(array_slice($vars['r'], 0, 1), $vars['d'] > 0 ? [$vars['d']] : []) as $vid) {
                if (!@AC_GetLoggingStatus($archives[0], $vid)) {
                    $missing[] = $vid;
                }
            }
        }
        return array_values(array_unique($missing));
    }

    private function HistoryHint(): string
    {
        $missing = $this->UnloggedHistoryVariables();
        if ($missing === []) {
            return $this->Translate('Charts in the tile: all humidity variables used are logged.');
        }
        $names = array_map(fn ($v) => IPS_GetLocation($v) . ' (#' . $v . ')', $missing);
        return $this->Translate('Charts in the tile only show logged variables. Not logged:') . ' ' . implode(', ', $names);
    }

    /** 5-minute averages of the last 24 h, oldest first. */
    private function Points(int $archive, int $vid): array
    {
        if ($vid <= 0) {
            return [];
        }
        $points = [];
        $values = @AC_GetAggregatedValues($archive, $vid, 5, time() - 86400, time(), 0);
        foreach (is_array($values) ? $values : [] as $v) {
            $points[] = [(int) $v['TimeStamp'], round((float) $v['Avg'], 1)];
        }
        usort($points, fn ($a, $b) => $a[0] <=> $b[0]);
        return $points;
    }

    private function Conditions(): array
    {
        $winterId = $this->ReadPropertyInteger('HeatingSeasonVariable');
        $winter = $winterId <= 0 || !IPS_VariableExists($winterId) || (bool) GetValue($winterId) === $this->ReadPropertyBoolean('HeatingWinterValue');
        $outdoor = $this->Outdoor24h();
        $previous = $this->ReadAttributeBoolean('Season');
        $start = (float) $this->GetValueOr('SeasonStart', 10);
        $end = (float) $this->GetValueOr('SeasonEnd', 14);
        // hysteresis only on the temperature; short ventilation pauses do not reset it
        $tempOk = $outdoor === null || ($previous ? $outdoor <= $end : $outdoor < $start);
        $ventId = $this->ReadPropertyInteger('VentilationVariable');
        $ventValue = $ventId > 0 && IPS_VariableExists($ventId) ? GetValue($ventId) : null;
        $ventilation = $ventValue === null || (is_bool($ventValue) ? $ventValue : (float) $ventValue > $this->ReadPropertyFloat('VentilationThreshold'));
        $presenceId = $this->ReadPropertyInteger('PresenceVariable');
        $presence = $presenceId <= 0 || !IPS_VariableExists($presenceId) || (bool) GetValue($presenceId);
        $dayId = $this->ReadPropertyInteger('DayNightVariable');
        $byTime = $this->ReadPropertyBoolean('DayNightByTime') || $dayId <= 0 || !IPS_VariableExists($dayId);
        $dayStart = $this->Minutes('DayStart', 7 * 60);
        $nightStart = $this->Minutes('NightStart', 21 * 60);
        $now = (int) date('G') * 60 + (int) date('i');
        if ($byTime) {
            // night may also start after midnight (start > end of the day period)
            $day = $dayStart <= $nightStart ? $now >= $dayStart && $now < $nightStart : $now >= $dayStart || $now < $nightStart;
        } else {
            $day = (bool) GetValue($dayId) === $this->ReadPropertyBoolean('DayValue');
        }
        return [
            'winter'      => $winter, 'outdoor' => $outdoor, 'tempOk' => $tempOk, 'ventilation' => $ventilation,
            'ventValue'   => $ventValue, 'presence' => $presence, 'day' => $day,
            'season'      => $winter && $tempOk && $ventilation,
            'target'      => (int) $this->GetValueOr($day ? 'TargetDay' : 'TargetNight', $day ? 45 : 50),
            'start'       => $start, 'end' => $end, 'byTime' => $byTime,
            // minutes until the night starts (also over midnight)
            'toNight'     => ($nightStart - $now + 1440) % 1440,
            'dayStart'    => sprintf('%02d:%02d', intdiv($dayStart, 60), $dayStart % 60),
            'nightStart'  => sprintf('%02d:%02d', intdiv($nightStart, 60), $nightStart % 60)
        ];
    }

    /** Minutes after midnight of a time variable (~UnixTimestampTime, only hour and minute count). */
    private function Minutes(string $ident, int $default): int
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false || $id === 0) {
            return $default;
        }
        $ts = (int) GetValue($id);
        return (int) date('G', $ts) * 60 + (int) date('i', $ts);
    }

    private function GetValueOr(string $ident, $default)
    {
        $id = @$this->GetIDForIdent($ident);
        return $id === false || $id === 0 ? $default : GetValue($id);
    }

    /** 24 h mean from the archive (hourly aggregation), otherwise the current value. */
    private function Outdoor24h(): ?float
    {
        $id = $this->ReadPropertyInteger('OutdoorTemperatureVariable');
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return null;
        }
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        if ($archives !== [] && @AC_GetLoggingStatus($archives[0], $id)) {
            $values = @AC_GetAggregatedValues($archives[0], $id, 0, time() - 86400, time(), 0);
            if (is_array($values) && count($values) >= 12) {
                return round(array_sum(array_column($values, 'Avg')) / count($values), 1);
            }
        }
        return round((float) GetValue($id), 1);
    }

    private function RegisterProfiles(): void
    {
        $profiles = [
            'VENTAA.Target'      => ['Drops', ' %rF', [30, 65, 5]],
            'VENTAA.HumidityOff' => ['Drops', ' %rF', [50, 75, 5]],
            'VENTAA.Temperature' => ['Temperature', ' °C', [0, 20, 1]]
        ];
        foreach ($profiles as $name => [$icon, $suffix, $range]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
            }
            IPS_SetVariableProfileIcon($name, $icon);
            IPS_SetVariableProfileText($name, '', $suffix);
            IPS_SetVariableProfileValues($name, $range[0], $range[1], $range[2]);
        }
        if (!IPS_VariableProfileExists('VENTAA.Season')) {
            IPS_CreateVariableProfile('VENTAA.Season', VARIABLETYPE_BOOLEAN);
        }
        IPS_SetVariableProfileIcon('VENTAA.Season', 'Snowflake');
        IPS_SetVariableProfileAssociation('VENTAA.Season', 0, $this->Translate('No'), '', -1);
        IPS_SetVariableProfileAssociation('VENTAA.Season', 1, $this->Translate('Active'), '', 0x5ec8e5);
    }

    private function UpdateTile(array $c): void
    {
        $this->UpdateVisualizationValue(json_encode($this->TileData($c), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function TileData(array $c): array
    {
        $translations = [];
        foreach (['Automation', 'ON', 'OFF', 'Heating season', 'Pause', 'Heating', 'Winter', 'Summer', 'Outdoor 24 h mean', 'Ventilation running',
            'Somebody at home', 'yes', 'no', 'Day – automatic', 'Night – sleep mode', 'Target', 'Sure?', 'Off from', 'not configured',
            'Target day', 'Target night', 'Devices', 'Off', 'Auto', 'Sleep', 'On', 'Online', 'Offline', 'Refill water', 'Disc', 'Cleaning',
            'days', 'due', 'no devices – add them in the instance configuration', 'Dehumidifier', 'Tank full',
            'Room humidity – last 24 h', 'no history yet', 'Comfort 40–60 %', 'Room', 'Device', 'Standby', 'Day from', 'Night from',
            'by variable', 'Day/night'] as $text) {
            $translations[$text] = $this->Translate($text);
        }
        $vent = $c['ventValue'];
        return [
            'active'           => (bool) $this->GetValueOr('Active', false), 'season' => $c['season'], 'winter' => $c['winter'],
            'winterConfigured' => $this->ReadPropertyInteger('HeatingSeasonVariable') > 0,
            'outdoor'          => $c['outdoor'], 'tempOk' => $c['tempOk'], 'start' => $c['start'],
            'ventilation'      => $c['ventilation'], 'ventText' => $vent === null ? null : (is_bool($vent) ? ($vent ? 'ON' : 'OFF') : round((float) $vent) . ' W'),
            'presence'         => $c['presence'], 'presenceConfigured' => $this->ReadPropertyInteger('PresenceVariable') > 0,
            'day'              => $c['day'], 'target' => $c['target'], 'targetDay' => (int) $this->GetValueOr('TargetDay', 45),
            'targetNight'      => (int) $this->GetValueOr('TargetNight', 50), 'humidityOff' => (int) $this->GetValueOr('HumidityOff', 60),
            'reason'           => (string) $this->GetValueOr('Reason', ''), 'theme' => $this->ReadPropertyInteger('TileTheme'), 't' => $translations,
            'devices'          => $this->DeviceStates($c), 'dehumTarget' => (int) $this->GetValueOr('DehumidifyTarget', 60),
            'history'          => $this->History(), 'now' => time(),
            'byTime'           => $c['byTime'],
            'dayStart'         => $c['dayStart'], 'nightStart' => $c['nightStart']
        ];
    }
}
