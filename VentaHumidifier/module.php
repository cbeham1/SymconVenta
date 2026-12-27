<?php

declare(strict_types=1);

/**
 * Venta Humidifier – one Venta humidifier / airwasher on the local network (no cloud).
 *
 * Protocols (local, undocumented, see README):
 *  - v0: raw TCP port 48000 ("GET /Complete", "POST /Action"), header with Hash/DeviceName/DeviceType/MacAddress.
 *        Devices: LP60/LPH60, LW60(T), LW62(T), AH902/AW902. A new client must be authorized on the device once
 *        (answer NAUTH/PAUTH until then). Only ONE field per POST /Action is accepted.
 *  - v2: HTTP POST /datastructure (empty body = read, {"Action":{...}} = set). Devices: LW73/LW74, LP73/LP74.
 */
class VentaHumidifier extends IPSModule
{
    private const STATUS_NO_HOST = 201;
    private const STATUS_OFFLINE = 202;
    private const STATUS_NOT_AUTHORIZED = 203;
    private const STATUS_UNKNOWN_PROTOCOL = 204;

    private const PROTOCOL_AUTO = 0;
    private const PROTOCOL_V0 = 1;
    private const PROTOCOL_V2 = 2;

    private const SENTINELS = [255.0, 65535.0, 4294967295.0];
    private const FAILURES_OFFLINE = 3;
    private const OFFLINE_RETRY = 600;
    private const MANUAL_OVERRIDE = 14400;
    private const COMMAND_PAUSE = 600;
    private const WATER_DELAY = 600;
    private const OFFLINE_NOTIFY = 7200;
    private const OFFLINE_LOG = 900;
    private const HUMIDITY_HYSTERESIS = 5.0;
    private const LEVEL_HYSTERESIS = 2.0;
    // device types with PM2.5 sensor (Measure.Dust): LP60, LPH60, LW60, AP902, AH902
    private const PM_TYPES = [1, 2, 3, 11, 12];
    // v0 Measure.WaterLevel
    private const WATER_STAGES = [0 => '–', 1 => 'low (yellow)', 2 => 'empty (red)', 3 => 'OK', 4 => 'overflow'];
    private const KINDS = [1 => 'Humidifier', 2 => 'Air washer', 3 => 'Air purifier'];
    private const MODES = [0 => 'Off', 1 => 'Automatic', 2 => 'Sleep mode', 3 => 'Level 1', 4 => 'Level 2', 5 => 'Level 3'];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Protocol', self::PROTOCOL_AUTO);
        $this->RegisterPropertyInteger('UpdateInterval', 120);
        $this->RegisterPropertyInteger('RoomHumidityVariable', 0);
        $this->RegisterPropertyFloat('TankVolume', 7.0);
        $this->RegisterPropertyInteger('DiscInterval', 120);
        $this->RegisterPropertyInteger('CleaningInterval', 14);
        $this->RegisterPropertyInteger('TileTheme', 0);
        $this->RegisterPropertyInteger('DeviceKind', 0);
        $this->RegisterPropertyInteger('NotifyVisualization', 0);
        $this->RegisterPropertyInteger('NotifyScript', 0);
        $this->RegisterPropertyBoolean('NotifyWater', true);
        $this->RegisterPropertyBoolean('NotifyMaintenance', true);
        $this->RegisterPropertyBoolean('NotifyOffline', true);

        $this->RegisterAttributeInteger('DetectedProtocol', 0);
        $this->RegisterAttributeString('Mac', '');
        $this->RegisterAttributeInteger('DeviceType', 0);
        $this->RegisterAttributeBoolean('HasLED', false);
        $this->RegisterAttributeInteger('Failures', 0);
        $this->RegisterAttributeInteger('LastTry', 0);
        $this->RegisterAttributeInteger('OfflineSince', 0);
        $this->RegisterAttributeBoolean('OfflineLogged', false);
        $this->RegisterAttributeInteger('ManualUntil', 0);
        $this->RegisterAttributeInteger('LastCommand', 0);
        $this->RegisterAttributeInteger('WaterSince', 0);
        $this->RegisterAttributeBoolean('TooHumid', false);
        $this->RegisterAttributeBoolean('SeasonActive', false);
        $this->RegisterAttributeString('Estimate', '{"Disc":true,"Cleaning":true}');
        $this->RegisterAttributeString('Notified', '{}');
        // last device counters (v2: ServiceT / DiscIonT) – a drop means the counter was reset at the device
        $this->RegisterAttributeInteger('CounterService', -1);
        // 1.16: one-time sync with the device counters (reset at the device before the counter was known)
        $this->RegisterAttributeBoolean('CounterSynced', false);
        $this->RegisterAttributeInteger('CounterDisc', -1);

        $this->RegisterTimer('Update', 0, 'VENTA_Update($_IPS[\'TARGET\']);');

        // The instance itself is a tile of the tile visualization (HTML-SDK)
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        if ($this->ReadPropertyInteger('Protocol') !== self::PROTOCOL_AUTO) {
            $this->WriteAttributeInteger('DetectedProtocol', $this->ReadPropertyInteger('Protocol'));
        }
        $this->RegisterProfiles();
        $this->MaintainVariables();
        if ($this->ReadPropertyString('Host') === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetStatus(self::STATUS_NO_HOST);
            $this->UpdateTile();
            return;
        }
        $this->WriteAttributeInteger('LastTry', 0);
        $this->SetStatus(IS_ACTIVE);
        $this->SetTimerInterval('Update', 5000);
        $this->UpdateTile();
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $protocol = $this->ReadAttributeInteger('DetectedProtocol');
        $text = $protocol === self::PROTOCOL_V0 ? 'v0 (TCP 48000)' : ($protocol === self::PROTOCOL_V2 ? 'v2 (HTTP)' : '–');
        $form['actions'][] = ['type' => 'Label', 'caption' => $this->Translate('Detected protocol') . ': ' . $text
            . ($this->ReadAttributeString('Mac') !== '' ? ' · MAC ' . $this->ReadAttributeString('Mac') : '')];
        return json_encode($form);
    }

    public function GetVisualizationTile(): string
    {
        $json = json_encode($this->TileData(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        return str_replace('/*__DATA__*/null', $json, (string) file_get_contents(__DIR__ . '/tile.html'));
    }

    public function RequestAction($Ident, $Value): void
    {
        switch ($Ident) {
            case 'Mode':
                $this->SetMode((int) $Value);
                break;
            case 'TargetHumidity':
                $this->SetTargetHumidity((int) $Value);
                break;
            case 'LED':
                $this->SetLED((bool) $Value);
                break;
            case 'LEDColor':
                $this->SetLEDColor((int) $Value);
                break;
            case 'Standby':
                $this->SetStandby((bool) $Value);
                break;
            case 'Automatic':
                $this->SetValue('Automatic', (bool) $Value);
                if ($Value) {
                    $this->WriteAttributeInteger('ManualUntil', 0);
                }
                $this->UpdateTile();
                break;
            case 'ResetDisc':
            case 'DiscReset':
                $this->ResetDisc();
                break;
            case 'ResetCleaning':
            case 'CleaningReset':
                $this->ResetCleaning();
                break;
            case 'DiscIntervalDays':
                $this->SetValue('DiscIntervalDays', max(30, min(180, (int) $Value)));
                $this->UpdateMaintenance();
                $this->UpdateTile();
                break;
            case 'CleaningIntervalDays':
                $this->SetValue('CleaningIntervalDays', max(7, min(56, (int) $Value)));
                $this->UpdateMaintenance();
                $this->UpdateTile();
                break;
            default:
                throw new Exception('Invalid Ident');
        }
    }

    /** Reads the device and updates all variables; returns false if the device did not answer. */
    public function Update(): bool
    {
        $this->SetTimerInterval('Update', max(30, $this->ReadPropertyInteger('UpdateInterval')) * 1000);
        // 1.9: Symcon starts or shuts down -> no polling, no notification scripts (would block the shutdown)
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return false;
        }
        if ($this->ReadPropertyString('Host') === '') {
            return false;
        }
        $online = $this->GetValue('Online');
        $now = time();
        // Offline devices (e.g. stored away in summer) are only asked every 10 minutes
        $sender = $_IPS['SENDER'] ?? '';
        if (!$online && $sender === 'TimerEvent' && $now - $this->ReadAttributeInteger('LastTry') < self::OFFLINE_RETRY) {
            $this->UpdateMaintenance();
            return false;
        }
        $this->WriteAttributeInteger('LastTry', $now);
        $result = $this->Read();
        if (!$result['ok']) {
            $failures = $this->ReadAttributeInteger('Failures') + 1;
            $this->WriteAttributeInteger('Failures', $failures);
            $this->SendDebug('Update', 'Failure ' . $failures . ': ' . $result['error'], 0);
            if (!empty($result['auth'])) {
                $this->SetValueIfChanged('Status', $this->Translate('Authorization on the device required'));
                $this->SetStatus(self::STATUS_NOT_AUTHORIZED);
                $this->Notify('auth', $this->Translate('Authorization on the device required') . ' (' . $result['error'] . ')');
            }
            if ($failures >= self::FAILURES_OFFLINE) {
                if ($online || $this->ReadAttributeInteger('OfflineSince') === 0) {
                    $this->WriteAttributeInteger('OfflineSince', $now);
                }
                // Warning only after OFFLINE_LOG seconds and only if the device should be on (not switched off on purpose)
                $since = $this->ReadAttributeInteger('OfflineSince');
                if (!$this->ReadAttributeBoolean('OfflineLogged') && $now - $since >= self::OFFLINE_LOG && $this->ExpectOnline()) {
                    $this->WriteAttributeBoolean('OfflineLogged', true);
                    $this->LogMessage(sprintf($this->Translate('Device offline since %s: %s'), date('H:i', $since), $result['error']), KL_WARNING);
                } else {
                    $this->SendDebug('Update', 'Offline since ' . date('H:i', $since) . ' (no log warning yet)', 0);
                }
                $this->SetValueIfChanged('Online', false);
                if (empty($result['auth'])) {
                    $this->SetValueIfChanged('Status', $this->Translate('Offline'));
                    $this->SetStatus(self::STATUS_OFFLINE);
                }
                $this->CheckOfflineNotification();
            }
            $this->UpdateMaintenance();
            $this->UpdateTile();
            return false;
        }
        $this->ClearNotification('auth');
        $this->ClearNotification('offline');
        if ($this->ReadAttributeBoolean('OfflineLogged')) {
            $minutes = (int) round(($now - $this->ReadAttributeInteger('OfflineSince')) / 60);
            $this->LogMessage(sprintf($this->Translate('Device reachable again after %d min'), $minutes), KL_MESSAGE);
            $this->WriteAttributeBoolean('OfflineLogged', false);
        }
        $this->WriteAttributeInteger('Failures', 0);
        $this->WriteAttributeInteger('OfflineSince', 0);
        if ($this->GetStatus() !== IS_ACTIVE) {
            $this->SetStatus(IS_ACTIVE);
        }
        $this->ApplyData($this->Normalize($result['data']));
        $this->UpdateMaintenance();
        $this->UpdateTile();
        return true;
    }

    /** 0 Off, 1 Automatic, 2 Sleep mode, 3..5 fan level 1..3. Manual operation has priority over the automation for 4 h. */
    public function SetMode(int $Mode): bool
    {
        $Mode = max(0, min(5, $Mode));
        // 1.22: switching on by hand ends the standby of this device
        if ($Mode > 0 && $this->GetValue('Standby')) {
            $this->SetValue('Standby', false);
        }
        $target = $this->GetValue('TargetHumidity');
        $ok = $this->Send($this->ModeAction($Mode, $target > 0 ? $target : null), 'manual');
        $this->WriteAttributeInteger('ManualUntil', time() + self::MANUAL_OVERRIDE);
        if ($ok) {
            $this->SetValue('Mode', $Mode);
        }
        $this->Update();
        return $ok;
    }

    /**
     * 1.22: standby of this device – switches it off and keeps it off (the season automation does not switch it on) until
     * standby is switched off again or the device is switched on by hand.
     */
    public function SetStandby(bool $On): bool
    {
        $this->SetValue('Standby', $On);
        $this->WriteAttributeInteger('ManualUntil', 0);
        $ok = true;
        if ($On) {
            $this->SetValueIfChanged('Reason', $this->Translate('Standby – stays off'));
            if ($this->GetValue('Online') && (int) $this->GetValue('Mode') !== 0) {
                $ok = $this->Send(['Power' => false], 'standby');
                $this->WriteAttributeInteger('LastCommand', time());
                if ($ok) {
                    $this->SetValue('Mode', 0);
                }
            }
        } else {
            // the season automation takes over again at its next run
            $this->WriteAttributeInteger('LastCommand', 0);
            $this->SetValueIfChanged('Reason', $this->Translate('Standby off – automation takes over at the next run'));
        }
        $this->UpdateTile();
        return $ok;
    }

    public function SetTargetHumidity(int $Humidity): bool
    {
        $Humidity = max(30, min(70, $Humidity));
        $ok = $this->Send(['TargetHum' => $Humidity], 'manual');
        $this->WriteAttributeInteger('ManualUntil', time() + self::MANUAL_OVERRIDE);
        if ($ok) {
            $this->SetValue('TargetHumidity', $Humidity);
        }
        $this->Update();
        return $ok;
    }

    public function SetLED(bool $On): bool
    {
        $ok = $this->Send(['LEDStripActive' => $On], 'manual');
        if ($ok && @$this->GetIDForIdent('LED')) {
            $this->SetValue('LED', $On);
        }
        $this->Update();
        return $ok;
    }

    /**
     * 1.25: color of the LED strip (v2 devices), $Color as 0xRRGGBB. The device takes every channel only as 0..100
     * (#00FF00 is stored as #006400) -> channels are scaled 0..255 <-> 0..100.
     */
    public function SetLEDColor(int $Color): bool
    {
        $Color = max(0, min(0xFFFFFF, $Color));
        $ok = $this->Send(['LEDStrip' => self::ColorToDevice($Color)], 'manual');
        if ($ok && @$this->GetIDForIdent('LEDColor')) {
            $this->SetValue('LEDColor', $Color);
        }
        $this->Update();
        return $ok;
    }

    /** Hygiene disc changed: the remaining time starts again. */
    public function ResetDisc(): void
    {
        $this->ResetMaintenance('Disc', 'DiscChanged');
    }

    /** Device cleaned: the remaining time starts again. */
    public function ResetCleaning(): void
    {
        $this->ResetMaintenance('Cleaning', 'Cleaned');
    }

    /** Sends a raw action, e.g. VENTA_SendAction($id, '{"Power":true}'). */
    public function SendAction(string $Action): bool
    {
        $action = json_decode($Action, true);
        if (!is_array($action)) {
            return false;
        }
        $ok = $this->Send($action, 'script');
        $this->Update();
        return $ok;
    }

    /**
     * Called by the Venta Automation instance. $State (JSON): season (bool), mode (0 off, 1 automatic, 2 sleep, 3-5 level 1-3 up to the target), target (int),
     * humidityOff (float), reason (string). Returns the reason shown at the device.
     */
    public function ApplyAutomation(string $State): string
    {
        $s = json_decode($State, true);
        if (!is_array($s)) {
            return '';
        }
        $this->WriteAttributeBoolean('SeasonActive', (bool) ($s['season'] ?? false));
        // mode -1: the automation instance is switched off and only reports the season
        $reason = (int) ($s['mode'] ?? 0) < 0 ? $this->Translate('Season automation off – device is not switched') : $this->DecideAutomation($s);
        $this->SetValueIfChanged('Reason', $reason);
        $this->CheckOfflineNotification();
        $this->UpdateTile();
        return $reason;
    }

    /**
     * Announcement interface v1 (for announcement modules such as "Info Announcements"): only things to do –
     * refill water (alert), hygiene disc / cleaning due (notice), not reachable (notice). Empty if all is fine.
     * $Context (morning, noon, evening, now) is not used. Returns JSON {"version":1,"source","items":[{"topic","text","severity","reason"}]}.
     */
    public function GetAnnouncement(string $Context): string
    {
        $name = IPS_GetName($this->InstanceID);
        $items = [];
        if ($this->GetValue('WaterShortage') && (int) $this->GetValue('Mode') !== 0) {
            $items[] = ['topic' => 'water', 'text' => sprintf($this->Translate('%s: refill water.'), $name), 'severity' => 2,
                'reason'        => sprintf($this->Translate('Water %s'), $name)];
        }
        $estimate = json_decode($this->ReadAttributeString('Estimate'), true) ?: [];
        foreach (['Disc' => ['DiscRemaining', 7, 'Change the hygiene disc'], 'Cleaning' => ['CleaningRemaining', 1, 'Clean the device']] as $key => [$ident, $warn, $text]) {
            $rest = (int) $this->GetValue($ident);
            if ($rest <= $warn && empty($estimate[$key])) {
                $items[] = ['topic' => 'maintenance', 'severity' => 1, 'reason' => '',
                    'text'          => $name . ': ' . $this->Translate($text) . ', ' . $this->DueText($rest) . '.'];
            }
        }
        $since = $this->ReadAttributeInteger('OfflineSince');
        if ($since > 0 && $this->ExpectOnline() && time() - $since >= self::OFFLINE_NOTIFY) {
            $items[] = ['topic' => 'offline', 'severity' => 1, 'reason' => '',
                'text'          => sprintf($this->Translate('%s is not reachable.'), $name)];
        }
        return (string) json_encode(['version' => 1, 'source' => $name, 'items' => $items], JSON_UNESCAPED_UNICODE);
    }

    /** Compact state for the automation and scripts. */
    public function GetState(): string
    {
        $dust = @$this->GetIDForIdent('Dust');
        return json_encode([
            'name'     => IPS_GetName($this->InstanceID), 'kind' => $this->Kind(), 'kindText' => $this->Translate(self::KINDS[$this->Kind()]),
            'online'   => $this->GetValue('Online'), 'status' => $this->GetValue('Status'), 'mode' => $this->GetValue('Mode'),
            'target'   => $this->GetValue('TargetHumidity'), 'humidity' => $this->GetValue('RoomHumidity'),
            'water'    => $this->GetValue('WaterShortage'), 'warnings' => $this->GetValue('WarningText'),
            'dust'     => $dust ? GetValue($dust) : null, 'auto' => $this->GetValue('Automatic'), 'standby' => $this->GetValue('Standby'),
            'disc'     => $this->GetValue('DiscRemaining'), 'cleaning' => $this->GetValue('CleaningRemaining'), 'reason' => $this->GetValue('Reason')
        ], JSON_UNESCAPED_UNICODE);
    }

    /** 0xRRGGBB (0..255 per channel) -> "#RRGGBB" with 0..100 per channel, as the device expects it. */
    private static function ColorToDevice(int $Color): string
    {
        return sprintf('#%02X%02X%02X', (int) round(($Color >> 16 & 255) * 100 / 255), (int) round(($Color >> 8 & 255) * 100 / 255), (int) round(($Color & 255) * 100 / 255));
    }

    /** "#RRGGBB" of the device (0..100 per channel) -> 0xRRGGBB (0..255 per channel); null if invalid. */
    private static function ColorFromDevice($Value): ?int
    {
        if (!is_string($Value) || !preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $Value, $m)) {
            return null;
        }
        $c = array_map(fn ($h) => (int) round(min(100, hexdec($h)) * 255 / 100), [$m[1], $m[2], $m[3]]);
        return ($c[0] << 16) | ($c[1] << 8) | $c[2];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Automation
    // ---------------------------------------------------------------------------------------------------------------

    private function DecideAutomation(array $s): string
    {
        if ($this->Kind() === 3) {
            return $this->Translate('Air purifier – not controlled by the season automation');
        }
        // 1.22: standby keeps the device off, also against the automation
        if ($this->GetValue('Standby')) {
            if ($this->GetValue('Online') && (int) $this->GetValue('Mode') !== 0 && time() - $this->ReadAttributeInteger('LastCommand') >= self::COMMAND_PAUSE) {
                $this->WriteAttributeInteger('LastCommand', time());
                $this->Send(['Power' => false], 'standby');
                $this->Update();
            }
            return $this->Translate('Standby – stays off');
        }
        if (!$this->GetValue('Automatic')) {
            return $this->Translate('Automation off for this device');
        }
        if (!$this->GetValue('Online')) {
            return $this->Translate('Device offline');
        }
        $now = time();
        if ($this->ReadAttributeInteger('ManualUntil') > $now) {
            return sprintf($this->Translate('Operated manually – automation again at %s'), date('H:i', $this->ReadAttributeInteger('ManualUntil')));
        }
        $limit = (float) ($s['humidityOff'] ?? 60);
        $humidity = $this->GetValue('RoomHumidity');
        $tooHumid = $this->ReadAttributeBoolean('TooHumid');
        if ($humidity > 0) {
            $tooHumid = $tooHumid ? $humidity >= $limit - self::HUMIDITY_HYSTERESIS : $humidity >= $limit;
            $this->WriteAttributeBoolean('TooHumid', $tooHumid);
        }
        $mode = (int) ($s['mode'] ?? 0);
        $reason = (string) ($s['reason'] ?? '');
        if ($mode > 0 && $tooHumid) {
            $mode = 0;
            $reason = sprintf($this->Translate('Room humidity ≥ %d %% (mould protection)'), (int) $limit);
        }
        $target = $mode > 0 ? (int) ($s['target'] ?? 45) : null;
        if ($mode > 2) {
            $mode = $this->LevelOrSleep($mode, (int) $target, (float) $humidity);
        }
        if ($this->Fits($mode, $target)) {
            return $reason;
        }
        if ($now - $this->ReadAttributeInteger('LastCommand') < self::COMMAND_PAUSE) {
            // 1.26: the stored state may be older than the device (command applied after the last poll) -> read once before reporting it as pending
            if ($this->Update() && $this->Fits($mode, $target)) {
                return $reason;
            }
            return $reason . ' (' . $this->Translate('command pending') . ')';
        }
        $this->WriteAttributeInteger('LastCommand', $now);
        $this->Send($this->ModeAction($mode, $target), 'automation: ' . $reason);
        $this->Update();
        return $reason;
    }

    /** True if the device already runs in $mode (0 off, 1 automatic, 2 sleep, 3+ fan stage) with $target. */
    private function Fits(int $mode, ?int $target): bool
    {
        $current = $this->GetValue('Mode');
        // 1.29: a fixed level (3..5) has no target humidity on the device
        return $mode === 0 || $mode > 2 ? $current === $mode : ($current === $mode && $this->GetValue('TargetHumidity') === $target);
    }

    /**
     * 1.29: a fixed level does not know a target humidity, so the module regulates: level below the target, sleep mode
     * from the target on, level again from LEVEL_HYSTERESIS below it. Without a valid room humidity: sleep mode.
     */
    private function LevelOrSleep(int $level, int $target, float $humidity): int
    {
        if ($humidity <= 0 || $humidity >= $target) {
            return 2;
        }
        return $humidity <= $target - self::LEVEL_HYSTERESIS || $this->GetValue('Mode') === $level ? $level : 2;
    }

    private function ModeAction(int $mode, ?int $target): array
    {
        if ($mode === 0) {
            return ['Power' => false];
        }
        $action = ['Power' => true];
        if ($mode === 1) {
            $action += ['Automatic' => true, 'SleepMode' => false];
        } elseif ($mode === 2) {
            $action += ['Automatic' => true, 'SleepMode' => true];
        } else {
            $action += ['Automatic' => false, 'SleepMode' => false, 'FanSpeed' => $mode - 2];
        }
        if ($target !== null && $mode <= 2) {
            $action['TargetHum'] = $target;
        }
        return $action;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Communication
    // ---------------------------------------------------------------------------------------------------------------

    private function Read(): array
    {
        $protocol = $this->ReadAttributeInteger('DetectedProtocol');
        if ($protocol === self::PROTOCOL_V0) {
            return $this->Tcp(null);
        }
        if ($protocol === self::PROTOCOL_V2) {
            return $this->Http(null);
        }
        // Automatic detection: HTTP (v2) first, then TCP 48000 (v0)
        $http = $this->Http(null);
        if ($http['ok']) {
            $this->WriteAttributeInteger('DetectedProtocol', self::PROTOCOL_V2);
            return $http;
        }
        $tcp = $this->Tcp(null);
        if ($tcp['ok'] || !empty($tcp['auth'])) {
            $this->WriteAttributeInteger('DetectedProtocol', self::PROTOCOL_V0);
            return $tcp;
        }
        return ['ok' => false, 'error' => 'HTTP: ' . $http['error'] . ' / TCP 48000: ' . $tcp['error']];
    }

    private function Send(array $action, string $source): bool
    {
        $protocol = $this->ReadAttributeInteger('DetectedProtocol');
        if ($protocol === self::PROTOCOL_V0) {
            // v0 devices accept only ONE field per command – several fields in one command are silently ignored
            $ok = true;
            foreach (['Power', 'Automatic', 'SleepMode', 'FanSpeed', 'TargetHum', 'LEDStripActive'] as $field) {
                if (!array_key_exists($field, $action) || ($field !== 'Power' && ($action['Power'] ?? true) === false)) {
                    continue;
                }
                $ok = $this->Tcp([$field => $action[$field]])['ok'] && $ok;
                IPS_Sleep(800);
            }
            foreach (array_diff_key($action, array_flip(['Power', 'Automatic', 'SleepMode', 'FanSpeed', 'TargetHum', 'LEDStripActive'])) as $field => $value) {
                $ok = $this->Tcp([$field => $value])['ok'] && $ok;
                IPS_Sleep(800);
            }
        } elseif ($protocol === self::PROTOCOL_V2) {
            $ok = $this->Http($action)['ok'];
        } else {
            $ok = false;
        }
        if (!$ok && $protocol === self::PROTOCOL_V0) {
            // 1.10: v0 devices (LPH60) sometimes do not confirm a single field although it is applied -> read back
            IPS_Sleep(1000);
            $missing = $this->MissingFields($action);
            // 1.28: send only the fields again that the device has not taken over (single commands get lost now and then);
            // null = device could not be read -> only read again
            for ($try = 1; $try <= 3 && $missing !== []; $try++) {
                $this->SendDebug('Send', $missing === null ? 'read-back failed, reading again' : 'read-back differs, sending again: ' . json_encode($missing), 0);
                foreach ($missing ?? [] as $field => $value) {
                    $this->Tcp([$field => $value]);
                    IPS_Sleep(800);
                }
                IPS_Sleep(1000);
                $missing = $this->MissingFields($action);
            }
            $ok = $missing === [];
            $this->SendDebug('Send', 'read-back ' . ($ok ? 'matches' : 'differs'), 0);
        }
        $this->SendDebug('Send', json_encode($action) . ' (' . $source . ') -> ' . ($ok ? 'OK' : 'FAILED'), 0);
        if (!$ok) {
            $this->LogMessage($this->Translate('Command failed') . ': ' . json_encode($action), KL_WARNING);
        }
        return $ok;
    }

    /**
     * v0: reads the device and returns the commanded fields that are not set, null if it cannot be read
     * (Automatic is skipped: sleep mode resets it on the LPH60).
     */
    private function MissingFields(array $action): ?array
    {
        $read = $this->Tcp(null);
        $actual = $read['ok'] ? ($read['data']['Action'] ?? null) : null;
        if (!is_array($actual)) {
            return null;
        }
        $missing = [];
        $power = (bool) ($action['Power'] ?? ($actual['Power'] ?? false));
        foreach (['Power', 'SleepMode', 'FanSpeed', 'TargetHum'] as $field) {
            if (!array_key_exists($field, $action) || ($field !== 'Power' && !$power)) {
                continue;
            }
            if (!array_key_exists($field, $actual) || (is_bool($action[$field]) ? (bool) $actual[$field] !== $action[$field] : (int) $actual[$field] !== (int) $action[$field])) {
                $missing[$field] = $action[$field];
            }
        }
        return $missing;
    }

    /** v2: HTTP POST /datastructure. */
    private function Http(?array $action): array
    {
        $ch = curl_init('http://' . $this->ReadPropertyString('Host') . '/datastructure');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $action === null ? '' : json_encode(['Action' => $action])
        ]);
        $answer = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $this->SendDebug('HTTP', ($action === null ? 'read' : json_encode($action)) . ' -> ' . $code . ' ' . (is_string($answer) ? $answer : $error), 0);
        if (!is_string($answer) || $code !== 200) {
            return ['ok' => false, 'error' => $error !== '' ? $error : 'HTTP ' . $code];
        }
        $data = json_decode($answer, true);
        if (!is_array($data) || !isset($data['Measure'], $data['Action'])) {
            return ['ok' => false, 'error' => 'no measurements in answer'];
        }
        return ['ok' => true, 'data' => $data];
    }

    /** v0: raw TCP port 48000. $action = null -> "GET /Complete", otherwise "POST /Action". */
    private function Tcp(?array $action): array
    {
        $header = ['Hash' => '-42', 'DeviceName' => 'Symcon'];
        if ($this->ReadAttributeString('Mac') !== '') {
            $header += ['DeviceType' => $this->ReadAttributeInteger('DeviceType'), 'MacAddress' => $this->ReadAttributeString('Mac')];
        }
        $body = json_encode(['Header' => $header] + ($action === null ? [] : ['Action' => $action]), JSON_UNESCAPED_SLASHES);
        $message = ($action === null ? 'GET /Complete' : 'POST /Action') . "\nContent-Length: " . strlen($body) . "\n" . $body;
        $last = '';
        for ($try = 1; $try <= 3; $try++) {
            $socket = @fsockopen($this->ReadPropertyString('Host'), 48000, $errno, $errstr, 3);
            if ($socket === false) {
                return ['ok' => false, 'error' => 'TCP 48000: ' . $errstr];
            }
            stream_set_timeout($socket, 5);
            fwrite($socket, $message);
            $buffer = '';
            $start = microtime(true);
            while (!feof($socket) && microtime(true) - $start < 6 && strlen($buffer) < 20000) {
                $part = fread($socket, 4096);
                if ($part === false || ($part === '' && stream_get_meta_data($socket)['timed_out'])) {
                    break;
                }
                $buffer .= $part;
                // complete as soon as the body has reached the announced Content-Length
                if (preg_match('/Content-Length:\s*(\d+)\r?\n\r?\n?/', $buffer, $m, PREG_OFFSET_CAPTURE)
                    && strlen($buffer) - ($m[0][1] + strlen($m[0][0])) >= (int) $m[1][0]) {
                    break;
                }
            }
            fclose($socket);
            $last = $buffer;
            if ($buffer === '') {
                // the devices answer empty now and then -> retry
                IPS_Sleep(2000);
                continue;
            }
            $this->SendDebug('TCP', ($action === null ? 'read' : json_encode($action)) . ' -> ' . $buffer, 0);
            $first = (string) strtok($buffer, "\n");
            $data = $this->ExtractJson($buffer);
            // Remember MAC and device type from the header: needed for the authorization
            if (is_array($data['Header'] ?? null) && ($data['Header']['MacAdress'] ?? '') !== '' && $this->ReadAttributeString('Mac') === '') {
                $this->WriteAttributeString('Mac', (string) $data['Header']['MacAdress']);
                $this->WriteAttributeInteger('DeviceType', (int) ($data['Header']['DeviceType'] ?? 0));
                if ($try < 3) {
                    // ask again immediately with MAC and device type (otherwise the device answers NAUTH)
                    return $this->Tcp($action);
                }
            }
            if (preg_match('/^(NAUTH|PAUTH)/', $first, $m)) {
                return ['ok' => false, 'auth' => true, 'error' => $m[1]];
            }
            if ($action !== null) {
                return ['ok' => is_array($data), 'data' => $data, 'error' => is_array($data) ? '' : 'no confirmation'];
            }
            if (!is_array($data) || !isset($data['Measure'], $data['Action'])) {
                return ['ok' => false, 'error' => 'no measurements in answer'];
            }
            return ['ok' => true, 'data' => $data];
        }
        return ['ok' => false, 'error' => $last === '' ? 'no answer' : 'incomplete answer'];
    }

    /** JSON object of the answer; the devices append a control character (0x1C) after the JSON. */
    private function ExtractJson(string $buffer): ?array
    {
        $start = strpos($buffer, '{');
        $end = strrpos($buffer, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $data = json_decode(substr($buffer, $start, $end - $start + 1), true);
        return is_array($data) ? $data : null;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Data
    // ---------------------------------------------------------------------------------------------------------------

    private function Valid($value): bool
    {
        return is_numeric($value) && !in_array((float) $value, self::SENTINELS, true);
    }

    private function Normalize(array $d): array
    {
        $a = $d['Action'] ?? [];
        $m = $d['Measure'] ?? [];
        $i = $d['Info'] ?? [];
        $v0 = $this->ReadAttributeInteger('DetectedProtocol') === self::PROTOCOL_V0;
        $h = $m['Humidity'] ?? null;
        $humidity = $this->Valid($h) && $h > 0 && $h < 100 ? (float) $h : null;
        $temperature = null;
        if ($this->Valid($m['Temperature'] ?? null)) {
            $t = (float) $m['Temperature'];
            if ((int) ($a['TempUnit'] ?? 0) === 1) {
                $t = ($t - 32) * 5 / 9;
            }
            $temperature = $t >= -5 && $t <= 50 ? round($t, 1) : null;
        }
        $power = (bool) ($a['Power'] ?? false);
        $sleep = (bool) ($a['SleepMode'] ?? false);
        $auto = (bool) ($a['Automatic'] ?? false);
        $fan = (int) ($a['FanSpeed'] ?? 0);
        $target = $a['TargetHum'] ?? null;
        $water = $m['WaterLevel'] ?? null;
        $rpm = $m['FanRpm'] ?? null;
        $dust = $m['Dust'] ?? null;
        return [
            'deviceType' => (int) ($d['Header']['DeviceType'] ?? 0),
            'dust'       => $this->Valid($dust) && $dust >= 0 && $dust < 1000 ? (int) $dust : null,
            'power'      => $power,
            'mode'       => !$power ? 0 : ($sleep ? 2 : ($auto ? 1 : 2 + max(1, min(3, $fan)))),
            'target'     => $this->Valid($target) && $target > 0 && $target < 100 ? (int) $target : null,
            'humidity'   => $humidity,
            'temperature'=> $temperature,
            'water'      => !$v0 && $this->Valid($water) ? ((((int) ($i['Warnings'] ?? 0)) & 1) === 1 ? 0.0 : round((float) $water / 10000, 1)) : null,
            'waterStage' => $v0 && $this->Valid($water) ? (int) $water : null,
            'fan'        => $this->Valid($fan) ? $fan : null,
            'rpm'        => $this->Valid($rpm) && $rpm < 10000 ? (int) $rpm : null,
            'warnings'   => (int) ($i['Warnings'] ?? 0),
            'led'        => isset($a['LEDStripActive']) ? (bool) $a['LEDStripActive'] : null,
            'ledColor'   => self::ColorFromDevice($a['LEDStrip'] ?? null),
            // operating time since the last disc change in 5-minute steps
            'discMinutes'=> $this->Valid($i['DiscIonT'] ?? null) ? (int) $i['DiscIonT'] * 5 : null,
            // v2: operating time since the last cleaning in 10-minute steps (service indicator at 2016 = 14 days)
            'serviceMinutes' => !$v0 && $this->Valid($i['ServiceT'] ?? null) ? (int) $i['ServiceT'] * 10 : null,
            'invalid'        => $humidity === null || $temperature === null
        ];
    }

    private function ApplyData(array $w): void
    {
        $now = time();
        if ($w['deviceType'] > 0 && $w['deviceType'] !== $this->ReadAttributeInteger('DeviceType')) {
            $this->WriteAttributeInteger('DeviceType', $w['deviceType']);
            $this->MaintainVariables();
        }
        if ($w['led'] !== null && !$this->ReadAttributeBoolean('HasLED')) {
            $this->WriteAttributeBoolean('HasLED', true);
            $this->MaintainVariables();
        }
        if ($w['dust'] !== null && in_array($this->ReadAttributeInteger('DeviceType'), self::PM_TYPES, true)) {
            $this->SetValueIfChanged('Dust', $w['dust']);
        }
        $flags = $this->WarningFlags($w['warnings']);
        $this->SetValueIfChanged('WarningText', $flags === [] ? $this->Translate('none') : implode(', ', array_map([$this, 'Translate'], $flags)));
        $this->MaintainWaterVariables();
        $this->SetValueIfChanged('Online', true);
        $this->SetValue('LastResponse', $now);
        $this->SetValueIfChanged('Mode', $w['mode']);
        if ($w['target'] !== null) {
            $this->SetValueIfChanged('TargetHumidity', $w['target']);
        }
        if ($w['led'] !== null) {
            $this->SetValueIfChanged('LED', $w['led']);
        }
        if ($w['ledColor'] !== null) {
            $this->SetValueIfChanged('LEDColor', $w['ledColor']);
        }
        foreach (['humidity'   => 'DeviceHumidity', 'temperature' => 'Temperature', 'water' => 'WaterLevel', 'waterStage' => 'WaterStage',
            'fan'              => 'FanSpeed', 'rpm' => 'FanRpm'] as $key => $ident) {
            if ($w[$key] !== null) {
                $this->SetValueIfChanged($ident, $w[$key]);
            }
        }
        $this->SetValueIfChanged('Warnings', $w['warnings']);
        $room = $this->RoomHumidity($w['humidity']);
        if ($room !== null) {
            $this->SetValueIfChanged('RoomHumidity', round($room, 1));
        }

        // First contact: estimate the last disc change / cleaning from the counters of the device
        $estimate = json_decode($this->ReadAttributeString('Estimate'), true) ?: [];
        if (!empty($estimate['Disc']) && $w['discMinutes'] !== null) {
            $this->SetValue('DiscChanged', $now - $w['discMinutes'] * 60);
            unset($estimate['Disc']);
        }
        if (!empty($estimate['Cleaning'])) {
            if ($w['serviceMinutes'] !== null) {
                $this->SetValue('Cleaned', $now - $w['serviceMinutes'] * 60);
            } elseif ($this->GetValue('Cleaned') === 0) {
                $this->SetValue('Cleaned', $now);
            }
            unset($estimate['Cleaning']);
        }
        $this->WriteAttributeString('Estimate', json_encode($estimate));
        // 1.15: v2 devices (LW73/LW74) can only be reset at the device (no API command) – take over the reset from the counter drop
        if ($this->ReadAttributeInteger('DetectedProtocol') === self::PROTOCOL_V2) {
            foreach (['Cleaning' => ['serviceMinutes', 'CounterService', 'Cleaned'], 'Disc' => ['discMinutes', 'CounterDisc', 'DiscChanged']] as $key => [$field, $attribute, $ident]) {
                if ($w[$field] === null) {
                    continue;
                }
                $previous = $this->ReadAttributeInteger($attribute);
                $fromDevice = $now - $w[$field] * 60;
                if ($previous >= 0 && $w[$field] < $previous) {
                    $this->SetValue($ident, $fromDevice);
                    $this->ClearNotification(strtolower($key));
                    $this->LogMessage(sprintf('%s: %s (%d -> %d min)', $this->Translate($key), $this->Translate('reset at the device'), $previous, $w[$field]), KL_NOTIFY);
                } elseif (!$this->ReadAttributeBoolean('CounterSynced') && $fromDevice > $this->GetValue($ident) + 86400) {
                    // 1.16: reset at the device happened before the module knew the counter – take over the newer date once
                    $this->SetValue($ident, $fromDevice);
                    $this->ClearNotification(strtolower($key));
                    $this->LogMessage(sprintf('%s: %s (%s)', $this->Translate($key), $this->Translate('taken over from the device counter'), date('d.m.Y H:i', $fromDevice)), KL_NOTIFY);
                }
                $this->WriteAttributeInteger($attribute, $w[$field]);
            }
            $this->WriteAttributeBoolean('CounterSynced', true);
        }

        // Water shortage: bit 1 of the warnings (v0: tank red, v2: water) - shown also while switched off,
        // notification only while switched on and after 10 minutes
        $shortage = ($w['warnings'] & 1) === 1;
        if ($shortage && $this->ReadAttributeInteger('WaterSince') === 0) {
            $this->WriteAttributeInteger('WaterSince', $now);
        } elseif (!$shortage) {
            $this->WriteAttributeInteger('WaterSince', 0);
        }
        $this->SetValueIfChanged('WaterShortage', $shortage);
        if ($shortage && $w['power'] && $now - $this->ReadAttributeInteger('WaterSince') >= self::WATER_DELAY) {
            if ($this->ReadPropertyBoolean('NotifyWater')) {
                $this->Notify('water', sprintf($this->Translate('Refill water (warning code %d)'), $w['warnings']));
            }
        } elseif (!$shortage) {
            $this->ClearNotification('water');
        }
        $status = $w['invalid'] ? 'Invalid values' : ($shortage && $w['power'] ? 'Refill water' : ($w['power'] ? self::MODES[$w['mode']] : 'Off'));
        $this->SetValueIfChanged('Status', $this->Translate($status));
    }

    /** Warning bits (meaning as in the Home Assistant integration ha-venta). */
    private function WarningFlags(int $warnings): array
    {
        $bits = $this->ReadAttributeInteger('DetectedProtocol') === self::PROTOCOL_V0
            ? [1 => 'Refill water', 2 => 'Water low soon', 4 => 'Door open', 16 => 'Clean the filter', 32 => 'Change the hygiene disc', 64 => 'Clean the device', 128 => 'Check the water inlet', 256 => 'Service due']
            : [1 => 'Refill water', 2 => 'Change the hygiene disc', 4 => 'Clean the device', 8 => 'Clean the filter', 16 => 'Service due', 32 => 'Change the hygiene disc', 64 => 'Clean the device', 128 => 'Check the water inlet'];
        $flags = [];
        foreach ($bits as $bit => $text) {
            if (($warnings & $bit) !== 0 && !in_array($text, $flags, true)) {
                $flags[] = $text;
            }
        }
        return $flags;
    }

    /** 1 humidifier, 2 air washer, 3 air purifier – from the property or the device type reported by the device. */
    private function Kind(): int
    {
        $kind = $this->ReadPropertyInteger('DeviceKind');
        if ($kind > 0) {
            return $kind;
        }
        $type = $this->ReadAttributeInteger('DeviceType');
        if ($type === 11) {
            return 3;
        }
        return in_array($type, [3, 4, 5, 6, 106, 107], true) ? 2 : 1;
    }

    /** Room humidity: room sensor if it changed within 24 h, otherwise the sensor of the device. */
    private function RoomHumidity(?float $device): ?float
    {
        $id = $this->ReadPropertyInteger('RoomHumidityVariable');
        if ($id > 0 && IPS_VariableExists($id) && time() - IPS_GetVariable($id)['VariableChanged'] < 86400) {
            return (float) GetValue($id);
        }
        return $device;
    }

    private function UpdateMaintenance(): void
    {
        $estimate = json_decode($this->ReadAttributeString('Estimate'), true) ?: [];
        foreach (['Disc'  => ['DiscChanged', 'DiscRemaining', 'DiscInterval', 7, 'Change the hygiene disc'],
            'Cleaning'    => ['Cleaned', 'CleaningRemaining', 'CleaningInterval', 1, 'Clean the device']] as $key => [$date, $remaining, $interval, $warn, $text]) {
            $days = $this->IntervalDays($interval);
            $changed = $this->GetValue($date);
            $rest = $changed > 0 ? $days - (int) floor((time() - $changed) / 86400) : $days;
            $this->SetValueIfChanged($remaining, $rest);
            if ($rest <= $warn && empty($estimate[$key]) && $this->ReadPropertyBoolean('NotifyMaintenance')) {
                $this->Notify(strtolower($key), $this->Translate($text) . ': ' . $this->DueText($rest));
            } else {
                $this->ClearNotification(strtolower($key));
            }
        }
    }

    /** "due today", "due in 1 day" / "due in 3 days", "due for 1 day" / "due for 3 days" (singular and plural). */
    private function DueText(int $rest): string
    {
        if ($rest === 0) {
            return $this->Translate('due today');
        }
        if ($rest > 0) {
            return $rest === 1 ? $this->Translate('due in 1 day') : sprintf($this->Translate('due in %d days'), $rest);
        }
        return $rest === -1 ? $this->Translate('due for 1 day') : sprintf($this->Translate('due for %d days'), -$rest);
    }

    /** Interval in days: variable (changeable in the visualization), otherwise the property. */
    private function IntervalDays(string $property): int
    {
        $id = @$this->GetIDForIdent($property . 'Days');
        $days = $id ? (int) GetValue($id) : 0;
        return max(1, $days > 0 ? $days : $this->ReadPropertyInteger($property));
    }

    private function ResetMaintenance(string $key, string $ident): void
    {
        $this->SetValue($ident, time());
        $estimate = json_decode($this->ReadAttributeString('Estimate'), true) ?: [];
        unset($estimate[$key]);
        $this->WriteAttributeString('Estimate', json_encode($estimate));
        $this->ClearNotification(strtolower($key));
        $this->UpdateMaintenance();
        $this->UpdateTile();
    }

    /** A device that was switched off (mode Off, e.g. by the absence logic of the automation) may drop out of the WLAN – no warning then. */
    private function ExpectOnline(): bool
    {
        return (int) $this->GetValue('Mode') !== 0 && !$this->GetValue('Standby');
    }

    private function CheckOfflineNotification(): void
    {
        $since = $this->ReadAttributeInteger('OfflineSince');
        if ($since > 0 && $this->ExpectOnline() && $this->ReadAttributeBoolean('SeasonActive') && $this->GetValue('Automatic')
            && $this->ReadPropertyBoolean('NotifyOffline') && time() - $since >= self::OFFLINE_NOTIFY) {
            $this->Notify('offline', sprintf($this->Translate('Not reachable since %s – check power and WLAN'), date('d.m. H:i', $since)));
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Notifications: once per event, removed again when resolved
    // ---------------------------------------------------------------------------------------------------------------

    private function Notify(string $key, string $text): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $notified = json_decode($this->ReadAttributeString('Notified'), true) ?: [];
        if (isset($notified[$key])) {
            return;
        }
        $title = IPS_GetName($this->InstanceID);
        $this->SendDebug('Notify', $key . ': ' . $text, 0);
        $visualization = $this->ReadPropertyInteger('NotifyVisualization');
        if ($visualization > 0 && IPS_InstanceExists($visualization) && function_exists('VISU_PostNotification')) {
            @VISU_PostNotification($visualization, $title, $text, 'Warning', $this->InstanceID);
        }
        $script = $this->ReadPropertyInteger('NotifyScript');
        if ($script > 0 && IPS_ScriptExists($script)) {
            // asynchronous: never block the instance (e.g. while Symcon shuts down); KEY identifies the notification for remove
            IPS_RunScriptEx($script, ['EVENT' => $key, 'ACTION' => 'add', 'TEXT' => $text, 'TITLE' => $title, 'INSTANCE' => $this->InstanceID,
                'KEY'                         => $this->InstanceID . '-' . $key]);
        }
        $notified[$key] = true;
        $this->WriteAttributeString('Notified', json_encode($notified));
    }

    private function ClearNotification(string $key): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $notified = json_decode($this->ReadAttributeString('Notified'), true) ?: [];
        if (!isset($notified[$key])) {
            return;
        }
        $script = $this->ReadPropertyInteger('NotifyScript');
        if ($script > 0 && IPS_ScriptExists($script)) {
            IPS_RunScriptEx($script, ['EVENT' => $key, 'ACTION' => 'remove', 'RESULT' => $notified[$key], 'TITLE' => IPS_GetName($this->InstanceID), 'INSTANCE' => $this->InstanceID,
                'KEY'                         => $this->InstanceID . '-' . $key]);
        }
        unset($notified[$key]);
        $this->WriteAttributeString('Notified', json_encode($notified));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Variables, profiles, tile
    // ---------------------------------------------------------------------------------------------------------------

    private function RegisterProfiles(): void
    {
        if (!IPS_VariableProfileExists('VENTA.Mode')) {
            IPS_CreateVariableProfile('VENTA.Mode', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon('VENTA.Mode', 'Drops');
        foreach (self::MODES as $value => $name) {
            IPS_SetVariableProfileAssociation('VENTA.Mode', $value, $this->Translate($name), '', $value === 1 ? 0x2ecc71 : ($value === 2 ? 0x5ec8e5 : -1));
        }
        // Suffix " %" with min/max would be shown as share of the range -> " %rF"
        $this->Profile('VENTA.Target', VARIABLETYPE_INTEGER, 'Drops', ' %rF', [30, 70, 5]);
        $this->Profile('VENTA.Humidity', VARIABLETYPE_FLOAT, 'Drops', ' %', null, 1);
        $this->Profile('VENTA.Liter', VARIABLETYPE_FLOAT, 'Drops', ' l', null, 1);
        $this->Profile('VENTA.Days', VARIABLETYPE_INTEGER, 'Calendar', ' ' . $this->Translate('days'));
        if (!IPS_VariableProfileExists('VENTA.Online')) {
            IPS_CreateVariableProfile('VENTA.Online', VARIABLETYPE_BOOLEAN);
        }
        IPS_SetVariableProfileIcon('VENTA.Online', 'Network');
        IPS_SetVariableProfileAssociation('VENTA.Online', 0, $this->Translate('Offline'), '', 0xe74c3c);
        IPS_SetVariableProfileAssociation('VENTA.Online', 1, $this->Translate('Online'), '', 0x2ecc71);
        $this->Profile('VENTA.PM', VARIABLETYPE_INTEGER, 'Factory', ' µg/m³');
        $this->Profile('VENTA.DiscInterval', VARIABLETYPE_INTEGER, 'Calendar', ' ' . $this->Translate('days'), [30, 180, 10]);
        $this->Profile('VENTA.CleaningInterval', VARIABLETYPE_INTEGER, 'Calendar', ' ' . $this->Translate('days'), [7, 56, 7]);
        foreach (['VENTA.DiscReset' => 'Disc changed', 'VENTA.CleaningReset' => 'Cleaned'] as $name => $text) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
            }
            IPS_SetVariableProfileIcon($name, 'Repeat');
            IPS_SetVariableProfileAssociation($name, 1, $this->Translate($text), '', 0x2ecc71);
        }
        if (!IPS_VariableProfileExists('VENTA.WaterStage')) {
            IPS_CreateVariableProfile('VENTA.WaterStage', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon('VENTA.WaterStage', 'Drops');
        foreach (self::WATER_STAGES as $value => $text) {
            IPS_SetVariableProfileAssociation('VENTA.WaterStage', $value, $this->Translate($text), '', [0 => -1, 1 => 0xf39c12, 2 => 0xe74c3c, 3 => 0x2ecc71, 4 => 0x5ec8e5][$value]);
        }
    }

    private function Profile(string $name, int $type, string $icon, string $suffix, ?array $range = null, int $digits = 0): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, '', $suffix);
        if ($type === VARIABLETYPE_FLOAT) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        if ($range !== null) {
            IPS_SetVariableProfileValues($name, $range[0], $range[1], $range[2]);
        }
    }

    private function MaintainVariables(): void
    {
        $this->RegisterVariableBoolean('Online', $this->Translate('Online'), 'VENTA.Online', 1);
        $this->RegisterVariableString('Status', $this->Translate('Status'), '', 2);
        $this->RegisterVariableInteger('Mode', $this->Translate('Mode'), 'VENTA.Mode', 10);
        $this->EnableAction('Mode');
        $this->RegisterVariableInteger('TargetHumidity', $this->Translate('Target humidity'), 'VENTA.Target', 11);
        $this->EnableAction('TargetHumidity');
        // all v2 devices (LW73/74, LP73/74) have the LED strip -> variable exists before the first contact
        $hasLed = $this->ReadAttributeBoolean('HasLED') || $this->ReadAttributeInteger('DetectedProtocol') === self::PROTOCOL_V2;
        $this->MaintainVariable('LED', $this->Translate('LED strip'), VARIABLETYPE_BOOLEAN, '~Switch', 12, $hasLed);
        if ($hasLed) {
            $this->EnableAction('LED');
        }
        // 1.25: LED color only on v2 devices (the v0 LPH60 has no "LEDStrip" field)
        $hasColor = $this->ReadAttributeInteger('DetectedProtocol') === self::PROTOCOL_V2;
        $this->MaintainVariable('LEDColor', $this->Translate('LED color'), VARIABLETYPE_INTEGER, '~HexColor', 12, $hasColor);
        if ($hasColor) {
            $this->EnableAction('LEDColor');
        }
        $new = @$this->GetIDForIdent('Automatic') === false;
        $this->RegisterVariableBoolean('Automatic', $this->Translate('Automation'), '~Switch', 13);
        $this->EnableAction('Automatic');
        if ($new) {
            $this->SetValue('Automatic', true);
        }
        $this->RegisterVariableString('Reason', $this->Translate('Automation reason'), '', 14);
        $this->RegisterVariableBoolean('Standby', $this->Translate('Standby'), '~Switch', 15);
        $this->EnableAction('Standby');
        $this->RegisterVariableFloat('RoomHumidity', $this->Translate('Room humidity'), 'VENTA.Humidity', 20);
        $this->RegisterVariableFloat('DeviceHumidity', $this->Translate('Humidity at the device'), 'VENTA.Humidity', 21);
        $this->RegisterVariableFloat('Temperature', $this->Translate('Temperature'), '~Temperature', 22);
        $this->MaintainWaterVariables();
        $this->RegisterVariableBoolean('WaterShortage', $this->Translate('Water shortage'), '~Alert', 25);
        $this->RegisterVariableInteger('FanSpeed', $this->Translate('Fan level'), '', 26);
        $this->RegisterVariableInteger('FanRpm', $this->Translate('Fan speed'), '', 27);
        $this->RegisterVariableInteger('Warnings', $this->Translate('Warning code'), '', 28);
        $this->RegisterVariableString('WarningText', $this->Translate('Warnings'), '', 34);
        $this->MaintainVariable(
            'Dust',
            $this->Translate('Fine dust PM2.5'),
            VARIABLETYPE_INTEGER,
            'VENTA.PM',
            35,
            in_array($this->ReadAttributeInteger('DeviceType'), self::PM_TYPES, true)
        );
        $this->RegisterVariableInteger('LastResponse', $this->Translate('Last response'), '~UnixTimestamp', 29);
        $this->RegisterVariableInteger('DiscChanged', $this->Translate('Hygiene disc changed'), '~UnixTimestampDate', 30);
        $this->RegisterVariableInteger('DiscRemaining', $this->Translate('Hygiene disc remaining'), 'VENTA.Days', 31);
        $this->RegisterVariableInteger('Cleaned', $this->Translate('Last cleaning'), '~UnixTimestampDate', 32);
        $this->RegisterVariableInteger('CleaningRemaining', $this->Translate('Cleaning due in'), 'VENTA.Days', 33);
        // reset buttons and intervals as variables (for own visualization pages; the tile has its own buttons)
        $this->RegisterVariableInteger('DiscReset', $this->Translate('Hygiene disc'), 'VENTA.DiscReset', 36);
        $this->EnableAction('DiscReset');
        $this->RegisterVariableInteger('CleaningReset', $this->Translate('Cleaning'), 'VENTA.CleaningReset', 37);
        $this->EnableAction('CleaningReset');
        foreach (['DiscInterval' => ['Change the hygiene disc every', 'VENTA.DiscInterval', 38], 'CleaningInterval' => ['Clean the device every', 'VENTA.CleaningInterval', 39]] as $property => [$caption, $profile, $position]) {
            $new = @$this->GetIDForIdent($property . 'Days') === false;
            $this->RegisterVariableInteger($property . 'Days', $this->Translate($caption), $profile, $position);
            $this->EnableAction($property . 'Days');
            if ($new) {
                $this->SetValue($property . 'Days', $this->ReadPropertyInteger($property));
            }
        }
    }

    private function MaintainWaterVariables(): void
    {
        $protocol = $this->ReadAttributeInteger('DetectedProtocol');
        $this->MaintainVariable('WaterLevel', $this->Translate('Water level'), VARIABLETYPE_FLOAT, 'VENTA.Liter', 23, $protocol !== self::PROTOCOL_V0);
        $this->MaintainVariable('WaterStage', $this->Translate('Water level (stage)'), VARIABLETYPE_INTEGER, 'VENTA.WaterStage', 24, $protocol === self::PROTOCOL_V0);
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false || $id === 0) {
            return;
        }
        if ($this->GetValue($ident) !== $value || IPS_GetVariable($id)['VariableUpdated'] === 0) {
            $this->SetValue($ident, $value);
        }
    }

    private function UpdateTile(): void
    {
        $this->UpdateVisualizationValue(json_encode($this->TileData(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function TileData(): array
    {
        $get = function (string $ident)
        {
            $id = @$this->GetIDForIdent($ident);
            return $id === false || $id === 0 ? null : GetValue($id);
        };
        $translations = [];
        foreach (['Off', 'Auto', 'Sleep', 'Target', 'Automation', 'LED', 'LED color', 'Temperature', 'Humidity at the device', 'Fan', 'Level',
            'Water', 'refill', 'Hygiene disc', 'Cleaning', 'days', 'due', 'Cleaned', 'Disc changed', 'Sure?', 'Room humidity',
            'Online', 'Offline', 'Updated', 'last reached', 'never', 'Stage', 'PM2.5', 'Warnings', 'none', 'Standby',
            'Reset at the device: hold Power for 4 s, then hold SERVICE (cleaning) or DISK (hygiene disc) until it goes out'] as $text) {
            $translations[$text] = $this->Translate($text);
        }
        return [
            'online'      => (bool) $get('Online'), 'status' => (string) $get('Status'), 'mode' => (int) $get('Mode'),
            'target'      => (int) $get('TargetHumidity'), 'auto' => (bool) $get('Automatic'), 'led' => $get('LED'),
            'ledColor'    => $get('LEDColor'),
            'standby'     => (bool) $get('Standby'),
            'room'        => $get('RoomHumidity'), 'device' => $get('DeviceHumidity'), 'temperature' => $get('Temperature'),
            'water'       => $get('WaterLevel'), 'waterStage' => $get('WaterStage'), 'tank' => $this->ReadPropertyFloat('TankVolume'),
            'shortage'    => (bool) $get('WaterShortage'), 'fan' => $get('FanSpeed'),
            'disc'        => (int) $get('DiscRemaining'), 'discInterval' => $this->IntervalDays('DiscInterval'),
            'cleaning'    => (int) $get('CleaningRemaining'), 'cleaningInterval' => $this->IntervalDays('CleaningInterval'),
            'last'        => (int) $get('LastResponse'), 'reason' => (string) $get('Reason'),
            'kind'        => $this->Translate(self::KINDS[$this->Kind()]), 'purifier' => $this->Kind() === 3,
            'dust'        => $get('Dust'), 'warnings' => (string) $get('WarningText'),
            'stageText'   => $get('WaterStage') === null ? '' : $this->Translate(self::WATER_STAGES[(int) $get('WaterStage')] ?? '–'),
            'deviceReset' => $this->ReadAttributeInteger('DetectedProtocol') === self::PROTOCOL_V2,
            'theme'       => $this->ReadPropertyInteger('TileTheme'), 't' => $translations
        ];
    }
}
