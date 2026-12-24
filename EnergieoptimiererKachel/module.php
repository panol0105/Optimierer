<?php

declare(strict_types=1);

/**
 * Energieoptimierer Kachel – Kachel-Visualisierung (HTML-SDK) für IP-Symcon >= 7.1
 *
 * Zeigt und bedient eine Instanz "Energieverbrauch Optimierer" / "Energie Manager" von Symcon.
 * Es gibt keine feste Geräte- oder Variablenliste: Das Modul liest die Objekte unterhalb der
 * Optimierer-Instanz ein, ordnet sie den Geräten zu und wählt das Bedienelement anhand von
 * Darstellung bzw. Profil. Neue Geräte und neue Variablen erscheinen dadurch von selbst.
 */
class EnergieoptimiererKachel extends IPSModule
{
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const OPTIMIZER_GUID = '{2E863560-5434-7166-C3F6-111D5D471A43}';

    // Darstellungen (ab Symcon 8.0)
    private const P_LEGACY = '{4153A8D4-5C33-C65F-C1F3-7B61AAF99B1C}';
    private const P_VALUE = '{3319437D-7CDE-699D-750A-3C6A3841FA75}';
    private const P_INPUT = '{6F477326-1683-A2FD-D2E7-477F366ECB62}';
    private const P_SLIDER = '{6B9CAEEC-5958-C223-30F7-BD36569FC57A}';
    private const P_DATETIME = '{497C4845-27FA-6E4F-AE37-5D951D3BDBF9}';
    private const P_SWITCH = '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}';
    private const P_SHUTTER = '{6075FC22-69AF-B110-3749-C24138883082}';
    private const P_ENUM = '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}';
    private const P_DURATION = '{08A6AF76-394E-D354-48D5-BFC690488E4E}';

    // Aggregationsstufen des Archivs (AC_GetAggregatedValues)
    private const AGG_HOUR = 0;
    private const AGG_DAY = 1;
    private const AGG_5MIN = 5;
    private const AGG_1MIN = 6;

    private const RUN_LIMIT = 500;        // höchstens so viele Vorgänge an die Kachel senden
    private const RUN_SECONDS = 12.0;     // Zeitbudget für das Auswerten der Rohdaten
    private const HEAT_THRESHOLD = 30.0;  // W: ab hier gilt ein Verbraucher als eingeschaltet
    private const CHARGE_THRESHOLD = 100.0;

    // Objekttypen
    private const OT_CATEGORY = 0;
    private const OT_INSTANCE = 1;
    private const OT_VARIABLE = 2;
    private const OT_MEDIA = 5;
    private const OT_LINK = 6;

    private const MEDIA_LIMIT = 2097152; // größte Datei, die an die Kachel geht (2 MB)

    /**
     * Funktionen mit besonderer Darstellung. Alles, was hier nicht steht, wird trotzdem
     * angezeigt – als normale Zeile mit passendem Bedienelement.
     */
    private const ROLES = [
        'modus'               => 'mode',
        'mode'                => 'mode',
        'priorität'           => 'prio',
        'priority'            => 'prio',
        'status'              => 'status',
        'aktueller verbrauch' => 'usage',
        'current consumption' => 'usage',
        'current usage'       => 'usage',
        'ladung'              => 'soc',
        'charge'              => 'soc',
        'charging'            => 'soc',
        'betriebsmodus'       => 'opmode',
        'operating mode'      => 'opmode',
        'bedingung'           => 'cond',
        'condition'           => 'cond',
        'gesperrt'            => 'locked',
        'locked'              => 'locked',
        'gesperrt bis'        => 'lockedUntil',
        'locked until'        => 'lockedUntil'
    ];

    public function Create()
    {
        parent::Create();

        // Quelle
        $this->RegisterPropertyInteger('OptimizerInstance', 0); // 0 = automatisch suchen
        $this->RegisterPropertyBoolean('AllowControl', true);
        $this->RegisterPropertyBoolean('ShowHidden', false);

        // Überschuss bzw. verfügbare Leistung
        $this->RegisterPropertyString('SourceSelect', 'auto'); // auto, relative, absolute, off
        $this->RegisterPropertyInteger('SourceVariable', 0);
        $this->RegisterPropertyBoolean('SourceInvert', false);

        // Erweiterungen
        $this->RegisterPropertyString('Extras', '[]');
        $this->RegisterPropertyString('Devices', '[]');

        // Wallboxen: Werte der Wallbox-Instanz neben denen des Optimierers zeigen
        $this->RegisterPropertyBoolean('ShowWallbox', true);
        $this->RegisterPropertyString('PlugStates', '[]');
        $this->RegisterPropertyInteger('SessionGap', 30); // Minuten Pause, die noch zum selben Ladevorgang gehören

        // Darstellung
        $this->RegisterPropertyString('Title', 'Energieverbrauch Optimierer');
        $this->RegisterPropertyBoolean('ShowTitle', false);
        $this->RegisterPropertyInteger('TopOffset', 46);
        $this->RegisterPropertyString('Font', 'lokal');

        $this->RegisterTimer('FlushUpdate', 0, 'IPS_RequestAction($_IPS["TARGET"], "FlushUpdate", 0);');
        $this->RegisterTimer('Rescan', 0, 'IPS_RequestAction($_IPS["TARGET"], "Rescan", 0);');
        $this->RegisterTimer('Check', 0, 'IPS_RequestAction($_IPS["TARGET"], "Check", 0);');

        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $this->SetBuffer('Struct', '');
        $this->Rescan(true);
        // Sicherheitsnetz: Änderungen, für die Symcon keine Nachricht schickt (z. B. Profilgrenzen, Archivierung)
        $this->SetTimerInterval('Check', 60000);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->ApplyChanges();
                break;
            case VM_UPDATE:
                // Aktualisierung ohne Wertänderung: nichts zu senden
                if (is_array($Data) && array_key_exists(1, $Data) && !$Data[1]) {
                    break;
                }
                $this->ScheduleFlush();
                break;
            case MM_UPDATE:
                $this->ScheduleFlush();
                break;
            default:
                // Aufbau des Optimierers hat sich geändert: kurz sammeln, dann einmal neu einlesen
                $this->SetTimerInterval('Rescan', 500);
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'FlushUpdate':
                $this->SetTimerInterval('FlushUpdate', 0);
                $this->SetBuffer('FlushPending', '');
                $this->Broadcast(false);
                break;

            case 'Rescan':
                $this->SetTimerInterval('Rescan', 0);
                $this->Rescan(false);
                break;

            case 'Check':
                $this->Rescan(false);
                $this->Broadcast(false);
                // Lebenszeichen, damit die Kachel eine unterbrochene Verbindung erkennt
                $this->UpdateVisualizationValue(json_encode(['type' => 'values', 'v' => new stdClass()] + $this->Clock()));
                break;

            case 'Refresh':
                $this->Rescan(true);
                break;

            case 'Set':
                $request = is_string($Value) ? json_decode($Value, true) : $Value;
                if (is_array($request)) {
                    $this->UpdateVisualizationValue(json_encode($this->ExecuteSet($request)));
                    $this->ScheduleFlush();
                }
                break;

            case 'History':
                $request = is_string($Value) ? json_decode($Value, true) : $Value;
                if (is_array($request)) {
                    $this->UpdateVisualizationValue(json_encode($this->BuildHistory($request)));
                }
                break;

            case 'Sessions':
                $request = is_string($Value) ? json_decode($Value, true) : $Value;
                if (is_array($request)) {
                    $this->UpdateVisualizationValue(json_encode($this->BuildSessions($request)));
                }
                break;

            case 'Media':
                $request = is_string($Value) ? json_decode($Value, true) : $Value;
                if (is_array($request)) {
                    $this->UpdateVisualizationValue(json_encode($this->BuildMedia($request)));
                }
                break;

            default:
                throw new Exception('Invalid Ident: ' . $Ident);
        }
    }

    public function GetVisualizationTile()
    {
        $head = $this->FontCss()
            . '<style>:root{--top:' . max(0, $this->ReadPropertyInteger('TopOffset')) . 'px}</style>';
        $initial = '<script>'
            . 'handleMessage(' . json_encode($this->BuildState($this->GetStructure(), $this->ReadValues($this->GetStructure()))) . ');'
            . '</script>';
        $html = (string) file_get_contents(__DIR__ . '/module.html');
        return str_replace('<!--%%HEAD%%-->', $head, $html) . $initial;
    }

    // ---------------------------------------------------------------------
    //  Formular
    // ---------------------------------------------------------------------

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $structure = $this->BuildStructure();

        // Gerätenamen zur Auswahl anbieten; gespeicherte Namen bleiben wählbar
        $names = array_column($structure['devices'], 'source');
        foreach ($this->ReadList('Devices') as $row) {
            $names[] = (string) ($row['Name'] ?? '');
        }
        $options = [['caption' => '– bitte wählen –', 'value' => '']];
        foreach (array_unique(array_filter($names)) as $name) {
            $options[] = ['caption' => $name, 'value' => $name];
        }
        $this->SetDeviceOptions($form['elements'], $options);

        $rows = [];
        foreach ($this->AllNodes($structure) as $entry) {
            [$owner, $node] = $entry;
            $rows[] = [
                'Device'   => $owner,
                'Function' => $node['label'],
                'Control'  => $this->ControlName($node),
                'Edit'     => !empty($node['edit']) ? 'ja' : 'nein',
                'Logged'   => !empty($node['log']) ? 'ja' : 'nein',
                'Object'   => (string) $node['id']
            ];
        }
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'Detected') {
                $action['values'] = $rows;
            }
            if (($action['name'] ?? '') === 'DetectedInfo') {
                $action['caption'] = $structure['optimizer'] > 0
                    ? 'Eingelesen aus: ' . IPS_GetLocation($structure['optimizer']) . ' (#' . $structure['optimizer'] . ') – '
                        . count($structure['devices']) . ' Geräte, ' . count($rows) . ' Einträge'
                    : 'Keine Instanz „Energieverbrauch Optimierer“ / „Energie Manager“ gefunden.';
            }
        }
        unset($action);

        // Statuswerte der Wallboxen und wie die Kachel sie deutet
        $names = ['free' => 'Kein Auto angeschlossen', 'plugged' => 'Auto angeschlossen', 'charging' => 'Auto lädt', 'fault' => 'Störung', '' => 'unklar – Originaltext wird angezeigt'];
        $states = [];
        foreach ($structure['devices'] as $device) {
            foreach ($device['wb'] as $node) {
                if ($node['role'] !== 'wbStatus') {
                    continue;
                }
                $texts = array_column($node['opts'], 1);
                if (count($texts) === 0) {
                    $texts = [(string) @GetValueFormatted($node['id'])];
                }
                foreach ($texts as $text) {
                    $states[] = ['Device' => $device['name'], 'Text' => $text, 'State' => $names[$this->PlugClass((string) $text)] ?? ''];
                }
            }
        }
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'DetectedStates') {
                $action['values'] = $states;
                $action['visible'] = count($states) > 0;
            }
        }
        unset($action);
        return json_encode($form);
    }

    private function SetDeviceOptions(array &$elements, array $options): void
    {
        foreach ($elements as &$element) {
            if (($element['name'] ?? '') === 'Devices') {
                foreach ($element['columns'] as &$column) {
                    if ($column['name'] === 'Name') {
                        $column['edit'] = ['type' => 'Select', 'options' => $options];
                    }
                }
                unset($column);
            }
            if (isset($element['items']) && is_array($element['items'])) {
                $this->SetDeviceOptions($element['items'], $options);
            }
        }
        unset($element);
    }

    private function ControlName(array $node): string
    {
        $names = ['enum' => 'Auswahl', 'switch' => 'Schalter', 'slider' => 'Regler', 'number' => 'Zahleneingabe', 'time' => 'Uhrzeit',
            'datetime' => 'Datum/Uhrzeit', 'duration' => 'Dauer', 'text' => 'Text', 'media' => 'Datei', 'value' => 'Wert'];
        return $names[$node['ctl']] ?? $node['ctl'];
    }

    private function ReadList(string $property): array
    {
        $list = json_decode($this->ReadPropertyString($property), true);
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * Schrift Poppins wie bei den anderen Kachel-Modulen:
     * lokal aus webfront/user/fonts (URL /user/fonts/), von Google Fonts oder Arial.
     */
    private function FontCss(): string
    {
        $mode = $this->ReadPropertyString('Font');
        if ($mode === 'google') {
            return "<style>@import url('https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700&display=swap');</style>";
        }
        if ($mode !== 'lokal') {
            return '';
        }
        $dir = IPS_GetKernelDir() . 'webfront' . DIRECTORY_SEPARATOR . 'user' . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR;
        $cuts = [400 => 'Poppins-Regular', 600 => 'Poppins-SemiBold', 700 => 'Poppins-Bold'];
        $formats = ['woff2' => 'woff2', 'woff' => 'woff', 'ttf' => 'truetype'];
        $css = '';
        foreach ($cuts as $weight => $base) {
            foreach ($formats as $ext => $format) {
                if (is_file($dir . $base . '.' . $ext)) {
                    $css .= "@font-face{font-family:'Poppins';font-style:normal;font-weight:$weight;font-display:block;"
                        . "src:local('" . str_replace('-', ' ', $base) . "'),local('$base'),"
                        . "url('/user/fonts/" . rawurlencode($base . '.' . $ext) . "') format('$format');}";
                    break;
                }
            }
        }
        return $css === '' ? '' : '<style>' . $css . '</style>';
    }

    // ---------------------------------------------------------------------
    //  Aufbau des Optimierers einlesen
    // ---------------------------------------------------------------------

    private function FindOptimizer(): int
    {
        $id = $this->ReadPropertyInteger('OptimizerInstance');
        if ($id > 0) {
            return IPS_InstanceExists($id) ? $id : 0;
        }
        $list = @IPS_GetInstanceListByModuleID(self::OPTIMIZER_GUID);
        return is_array($list) && count($list) > 0 ? (int) $list[0] : 0;
    }

    /** Neu einlesen; nur bei einer echten Änderung (oder $force) Nachrichten neu anmelden und senden */
    private function Rescan(bool $force): void
    {
        $structure = $this->BuildStructure();
        $json = (string) json_encode($structure);
        if (!$force && $json === $this->GetBuffer('Struct')) {
            return;
        }
        $this->SetBuffer('Struct', $json);
        $this->RegisterWatch($structure);

        if ($structure['optimizer'] === 0) {
            $this->SetStatus(104);
        } else {
            $this->SetStatus(102);
        }
        $this->Broadcast(true);
    }

    private function GetStructure(): array
    {
        $structure = json_decode($this->GetBuffer('Struct'), true);
        return is_array($structure) ? $structure : $this->BuildStructure();
    }

    /** Nachrichten und Referenzen passend zum aktuellen Aufbau anmelden */
    private function RegisterWatch(array $structure): void
    {
        $wanted = [];
        $watch = function (int $id, array $messages) use (&$wanted)
        {
            foreach ($messages as $message) {
                $wanted[$id][$message] = $message;
            }
        };
        foreach ($structure['containers'] as $id) {
            $watch($id, [OM_CHILDADDED, OM_CHILDREMOVED, OM_CHANGENAME, OM_UNREGISTER, IM_CHANGESETTINGS]);
        }
        foreach ($structure['objects'] as $id) {
            $watch($id, [OM_CHANGENAME, OM_CHANGEPOSITION, OM_CHANGEHIDDEN, OM_CHANGEDISABLED, OM_UNREGISTER, LM_CHANGETARGET]);
        }
        $references = [];
        foreach ($this->AllNodes($structure) as $entry) {
            $node = $entry[1];
            $watch($node['id'], $node['ctl'] === 'media'
                ? [MM_UPDATE, OM_UNREGISTER]
                : [VM_UPDATE, VM_CHANGEPROFILENAME, VM_CHANGEPROFILEACTION, OM_CHANGEDISABLED, OM_UNREGISTER]);
            $references[$node['id']] = $node['id'];
        }

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                if ((int) $senderID !== 0 && !isset($wanted[$senderID][$message])) {
                    $this->UnregisterMessage($senderID, $message);
                }
            }
        }
        foreach ($wanted as $id => $messages) {
            foreach ($messages as $message) {
                $this->RegisterMessage($id, $message);
            }
        }

        // Referenzen nur auf selbst eingetragene Objekte: Der Optimierer darf seine Variablen jederzeit entfernen
        foreach ($this->GetReferenceList() as $referenceID) {
            $this->UnregisterReference($referenceID);
        }
        $own = [$this->ReadPropertyInteger('OptimizerInstance'), $this->ReadPropertyInteger('SourceVariable')];
        foreach ($this->ReadList('Extras') as $row) {
            $own[] = (int) ($row['VariableID'] ?? 0);
        }
        foreach ($this->ReadList('Devices') as $row) {
            $own[] = (int) ($row['Wallbox'] ?? 0);
        }
        foreach (array_unique($own) as $id) {
            if ($id > 0 && IPS_ObjectExists($id)) {
                $this->RegisterReference($id);
            }
        }
    }

    /** Liste aller angezeigten Einträge: [Gerätename, Eintrag] */
    private function AllNodes(array $structure): array
    {
        $result = [];
        foreach ($structure['general'] as $node) {
            $result[] = ['Allgemein', $node];
        }
        foreach ($structure['source'] === null ? [] : $structure['source']['nodes'] as $node) {
            $result[] = ['Quelle', $node];
        }
        foreach ($structure['devices'] as $device) {
            foreach ($device['nodes'] as $node) {
                $result[] = [$device['name'], $node];
            }
            foreach ($device['wb'] ?? [] as $node) {
                $result[] = [$device['name'] . ($device['own'] === 'wallbox' ? ' · Wallbox' : ' · Gerätewerte'), $node];
            }
        }
        return $result;
    }

    private function BuildStructure(): array
    {
        $optimizer = $this->FindOptimizer();
        $structure = ['optimizer' => $optimizer, 'containers' => [], 'objects' => [], 'general' => [], 'source' => null, 'devices' => []];

        $items = [];
        $config = [];
        if ($optimizer > 0) {
            $this->Collect($optimizer, '', 0, $items, $structure);
            $config = json_decode((string) @IPS_GetConfiguration($optimizer), true);
            $config = is_array($config) ? $config : [];
        }
        [$groups, $general] = $this->GroupItems($items);

        foreach ($general as $item) {
            $structure['general'][] = $item['node'];
        }
        $structure['source'] = $this->BuildSource($config);

        $rows = $this->ConfiguredDevices($config);
        foreach ($groups as $group) {
            $structure['devices'][] = $this->BuildDevice($group, $rows);
        }
        $this->AddExtras($structure);

        // Eigene Anpassungen: Anzeigename, Symbol, Maximalleistung, ausblenden
        $overrides = [];
        foreach ($this->ReadList('Devices') as $row) {
            $overrides[(string) ($row['Name'] ?? '')] = $row;
        }
        $devices = [];
        foreach ($structure['devices'] as $device) {
            $row = $overrides[$device['source']] ?? null;
            if ($row !== null) {
                if (!empty($row['Hide'])) {
                    continue;
                }
                if (trim((string) ($row['Caption'] ?? '')) !== '') {
                    $device['name'] = trim((string) $row['Caption']);
                }
                if (($row['Icon'] ?? 'auto') !== 'auto') {
                    $device['icon'] = (string) $row['Icon'];
                }
                if ((float) ($row['MaxPower'] ?? 0) > 0) {
                    $device['max'] = (float) $row['MaxPower'];
                }
            }
            $this->SetPowerFactors($device);
            $this->AttachOwnValues($device, (int) ($row['Wallbox'] ?? 0), $structure);
            $devices[] = $device;
        }
        $structure['devices'] = $devices;
        return $structure;
    }

    /**
     * Objekte unterhalb der Optimierer-Instanz sammeln. Kategorien und Unterinstanzen werden mitgelesen,
     * ihr Name gilt dann als Gerätename.
     */
    private function Collect(int $parentID, string $container, int $depth, array &$items, array &$structure): void
    {
        $structure['containers'][] = $parentID;
        $children = [];
        foreach (IPS_GetChildrenIDs($parentID) as $id) {
            $children[] = [$id, IPS_GetObject($id)];
        }
        usort($children, function ($a, $b)
        {
            return [$a[1]['ObjectPosition'], $a[0]] <=> [$b[1]['ObjectPosition'], $b[0]];
        });
        $showHidden = $this->ReadPropertyBoolean('ShowHidden');
        foreach ($children as [$id, $object]) {
            if (in_array($object['ObjectType'], [self::OT_CATEGORY, self::OT_INSTANCE], true)) {
                if ($depth < 2 && ($showHidden || !$object['ObjectIsHidden'])) {
                    $this->Collect($id, $object['ObjectName'], $depth + 1, $items, $structure);
                }
                continue;
            }
            if (!in_array($object['ObjectType'], [self::OT_VARIABLE, self::OT_MEDIA, self::OT_LINK], true)) {
                continue;
            }
            $structure['objects'][] = $id;
            if ($object['ObjectIsHidden'] && !$showHidden) {
                continue;
            }
            $target = $id;
            if ($object['ObjectType'] === self::OT_LINK) {
                $target = (int) IPS_GetLink($id)['TargetID'];
            }
            $name = IPS_GetName($id);
            $node = $this->BuildNode((string) $id, $target, $name, $object['ObjectIsDisabled']);
            if ($node === null) {
                continue;
            }
            [$device, $label] = self::SplitName($name);
            if ($device === '' && $container !== '') {
                $device = $container;
            }
            preg_match('/(\d{5})$/', (string) $object['ObjectIdent'], $match);
            $items[] = ['device' => $device, 'label' => $label, 'suffix' => $match[1] ?? '', 'role' => self::ROLES[mb_strtolower($label)] ?? '', 'node' => $node];
        }
    }

    /** "Ladepunkt 1 (Nord rechts) (Modus)" => ["Ladepunkt 1 (Nord rechts)", "Modus"] */
    private static function SplitName(string $name): array
    {
        $name = trim($name);
        if (preg_match('/^(.+?)\s*\(((?:[^()]|\([^()]*\))+)\)$/u', $name, $match)) {
            // "(§14a)", "(§9)": Zusatz zum Namen, kein Gerät
            if (mb_substr(trim($match[2]), 0, 1) !== '§') {
                return [trim($match[1]), trim($match[2])];
            }
        }
        return ['', $name];
    }

    /**
     * Einträge zu Geräten zusammenfassen: gleicher Gerätename oder gleiche Variablen-ID am Ende des Idents
     * (Mode12345, LockedUntil12345, ...). Umbenannte Variablen bleiben so beim richtigen Gerät und
     * gleichnamige Geräte getrennt.
     */
    private function GroupItems(array $items): array
    {
        $suffixes = array_count_values(array_filter(array_column($items, 'suffix')));
        $names = array_count_values(array_filter(array_column($items, 'device')));

        // Kommt eine Funktion unter demselben Namen mehrfach vor, sind es mehrere gleichnamige Geräte
        $seen = [];
        $double = [];
        foreach ($items as $item) {
            if ($item['device'] !== '') {
                $key = $item['device'] . "\0" . $item['label'];
                if (isset($seen[$key])) {
                    $double[$item['device']] = true;
                }
                $seen[$key] = true;
            }
        }

        $groups = [];
        $general = [];
        $byName = [];
        $bySuffix = [];
        $lastDouble = [];
        foreach ($items as $item) {
            $name = $item['device'];
            $suffix = (string) $item['suffix'];
            // Ohne Gerätename nur dann zuordnen, wenn die ID auch bei anderen Einträgen vorkommt
            if ($name === '' && ($suffix === '' || $suffixes[$suffix] < 2)) {
                $general[] = $item;
                continue;
            }
            // Ein einzelner Name in Klammern ohne bekannte Funktion ist kein Gerät
            if ($name !== '' && $names[$name] < 2 && $item['role'] === '' && ($suffix === '' || $suffixes[$suffix] < 2)) {
                $general[] = $item;
                continue;
            }
            if (isset($double[$name])) {
                if ($suffix !== '' && $suffixes[$suffix] >= 2) {
                    $key = $bySuffix[$suffix] ?? 'i' . $suffix;
                } else {
                    // Ohne ID gilt die Reihenfolge: eine wiederholte Funktion beginnt das nächste Gerät
                    $key = $lastDouble[$name] ?? 'n' . $name;
                    if (isset($groups[$key]) && in_array($item['label'], array_column($groups[$key], 'label'), true)) {
                        $key .= '+';
                    }
                }
                $lastDouble[$name] = $key;
            } else {
                $key = ($name !== '' ? ($byName[$name] ?? null) : null) ?? $bySuffix[$suffix] ?? ($name !== '' ? 'n' . $name : 'i' . $suffix);
                if ($name !== '') {
                    $byName[$name] = $key;
                }
            }
            if ($suffix !== '' && $suffixes[$suffix] >= 2) {
                $bySuffix[$suffix] = $bySuffix[$suffix] ?? $key;
            }
            $groups[$key][] = $item;
        }
        return [array_values($groups), $general];
    }

    /** Geräte aus der Konfiguration des Optimierers: Art, Maximalleistung, zugehörige IDs */
    private function ConfiguredDevices(array $config): array
    {
        $result = [];
        foreach (['Consumers' => 'consumer', 'EVs' => 'ev', 'Batteries' => 'battery'] as $property => $kind) {
            $rows = $config[$property] ?? [];
            $rows = is_string($rows) ? json_decode($rows, true) : $rows;
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $phases = max(1, (int) ($row['Phases'] ?? 1));
                $max = $kind === 'ev'
                    ? 230.0 * $phases * (float) ($row['MaxChargingCurrent'] ?? 0)
                    : (is_numeric($row['Usage'] ?? null) ? (float) $row['Usage'] : 0.0);
                $ids = [];
                foreach (['VariableID', 'CurrentUsageVariableID', 'LevelVariableID', 'DischargeVariableID', 'InstanceID'] as $field) {
                    if ((int) ($row[$field] ?? 0) > 1) {
                        $ids[] = (int) $row[$field];
                    }
                }
                $result[] = [
                    'kind'   => $kind,
                    'name'   => trim((string) ($row['Name'] ?? '')),
                    'max'    => $max,
                    'phases' => $phases,
                    'ampere' => $kind === 'ev' && (int) ($row['Unit'] ?? 0) === 1,
                    'invert' => (int) ($row['CurrentUsageInvert'] ?? 1) === -1,
                    'ids'    => $ids
                ];
            }
        }
        return $result;
    }

    private function BuildDevice(array $group, array $rows): array
    {
        // Häufigster Name gewinnt, falls einzelne Variablen umbenannt wurden
        $names = array_count_values(array_filter(array_column($group, 'device')));
        arsort($names);
        $name = (string) (array_key_first($names) ?? $group[0]['node']['label']);

        $suffixes = array_map('intval', array_filter(array_column($group, 'suffix')));
        $targets = array_map(function ($item)
        {
            return $item['node']['id'];
        }, $group);
        $match = null;
        foreach ($rows as $row) {
            if (count(array_intersect($suffixes, $row['ids'])) > 0) {
                $match = $row;
                break;
            }
        }
        if ($match === null) {
            foreach ($rows as $row) {
                if (($row['name'] !== '' && $row['name'] === $name) || count(array_intersect($targets, $row['ids'])) > 0) {
                    $match = $row;
                    break;
                }
            }
        }

        $nodes = [];
        foreach ($group as $item) {
            $node = $item['node'];
            $node['label'] = $item['label'];
            $node['role'] = $item['role'];
            $nodes[] = $node;
        }
        $kind = $match['kind'] ?? '';
        return [
            'key'    => 'd' . substr(md5($name . '|' . implode(',', array_unique($suffixes))), 0, 10),
            'source' => $name,
            'name'   => $name,
            'kind'   => $kind,
            'icon'   => $this->GuessIcon($name, $kind),
            'max'    => (float) ($match['max'] ?? 0),
            'phases' => (int) ($match['phases'] ?? 0),
            'ampere' => (bool) ($match['ampere'] ?? false),
            'invert' => (bool) ($match['invert'] ?? false),
            'nodes'  => $nodes
        ];
    }

    private function GuessIcon(string $name, string $kind): string
    {
        if ($kind === 'ev' || $kind === 'battery') {
            return $kind === 'ev' ? 'car' : 'battery';
        }
        $patterns = [
            'heat'    => '/heizstab|heizung|warmwasser|boiler|heater|therme/iu',
            'pump'    => '/wärmepumpe|heat ?pump|klima|lüftung|pool|pumpe|pump/iu',
            'car'     => '/ladepunkt|wallbox|ladestation|ladesäule|charger|e-?auto/iu',
            'battery' => '/speicher|batterie|battery|akku/iu'
        ];
        foreach ($patterns as $icon => $pattern) {
            if (preg_match($pattern, $name)) {
                return $icon;
            }
        }
        return 'plug';
    }

    /** Umrechnung in Watt für Status und Verbrauch; Maximalleistung notfalls aus dem Regler */
    private function SetPowerFactors(array &$device): void
    {
        foreach ($device['nodes'] as &$node) {
            if ($node['ctl'] === 'media') {
                continue;
            }
            $factor = self::WattFactor($node['suf']);
            if ($node['role'] === 'status') {
                if ($device['max'] <= 0 && $factor !== null && $node['max'] !== null) {
                    $device['max'] = (float) $node['max'] * $factor;
                }
                if ($factor === null && $node['type'] === 0) {
                    $factor = $device['max'] > 0 ? $device['max'] : null;
                } elseif ($factor === null && ($device['ampere'] || strtoupper(trim($node['suf'])) === 'A') && $device['phases'] > 0) {
                    $factor = 230.0 * $device['phases'];
                } elseif ($factor === null && $device['max'] > 0 && trim($node['suf']) === '%' && $node['max'] > 0) {
                    $factor = $device['max'] / (float) $node['max'];
                }
                $node['pf'] = $factor;
            } elseif ($node['role'] === 'usage') {
                // Laut Symcon wird der aktuelle Verbrauch in Watt angegeben
                $node['pf'] = ($factor ?? 1.0) * ($device['invert'] ? -1 : 1);
            } elseif ($factor !== null) {
                $node['pf'] = $factor;
            }
        }
        unset($node);
    }

    /**
     * Werte des Geräts selbst ergänzen (Wallbox, Heizstab). Ausgangspunkt sind die Variablen, die der Optimierer
     * schaltet oder misst; im Formular lässt sich das Objekt auch fest vorgeben.
     * Alle Werte werden nur angezeigt: Schalten bleibt Sache des Optimierers.
     */
    private function AttachOwnValues(array &$device, int $manual, array &$structure): void
    {
        $device['wb'] = [];
        $device['own'] = '';
        $isCar = $device['kind'] === 'ev' || $device['icon'] === 'car';
        if (!$this->ReadPropertyBoolean('ShowWallbox') || ($manual <= 0 && !$isCar && $device['icon'] !== 'heat')) {
            return;
        }
        $used = [];
        $targets = [];
        foreach ($device['nodes'] as $node) {
            $used[] = $node['id'];
            if (in_array($node['role'], ['status', 'usage'], true)) {
                $targets[] = $node['id'];
            }
        }
        if ($isCar) {
            foreach ($manual > 0 ? [$manual] : array_unique(array_map('IPS_GetParent', $targets)) as $parentID) {
                if ($parentID <= 0 || $parentID === $structure['optimizer'] || !IPS_ObjectExists($parentID)) {
                    continue;
                }
                $nodes = $this->ReadWallbox($parentID, $used);
                // Ohne Status, Leistung oder Strom ist es keine Wallbox, sondern z. B. nur eine Kategorie
                if (count(array_intersect(array_column($nodes, 'role'), ['wbStatus', 'wbPower', 'wbI1'])) > 0) {
                    $device['wb'] = $nodes;
                    $device['own'] = 'wallbox';
                    $structure['containers'][] = $parentID;
                    return;
                }
            }
            return;
        }
        $root = $manual > 0 ? $manual : $this->FindDeviceFolder($targets, $device['source'], $structure['optimizer']);
        if ($root > 0 && IPS_ObjectExists($root)) {
            $device['wb'] = $this->ReadDeviceValues($root, $used, $device, $structure);
            $device['own'] = count($device['wb']) > 0 ? 'values' : '';
        }
    }

    /**
     * Ordner des Geräts suchen: die nächste Kategorie oberhalb der Variablen, die zum Gerätenamen passt.
     * Bei KNX verteilen sich die Werte auf mehrere Instanzen innerhalb dieser Kategorie.
     */
    private function FindDeviceFolder(array $targets, string $name, int $optimizer): int
    {
        foreach ($targets as $target) {
            $id = IPS_GetParent($target);
            for ($level = 0; $level < 5 && $id > 0; $level++) {
                $object = IPS_GetObject($id);
                if ($object['ObjectType'] === self::OT_CATEGORY) {
                    $folder = (string) $object['ObjectName'];
                    if (mb_stripos($folder, $name) !== false || (mb_strlen($folder) > 3 && mb_stripos($name, $folder) !== false)
                        || preg_match('/heizstab|warmwasser|boiler/iu', $folder)) {
                        return $id;
                    }
                }
                $id = IPS_GetParent($id);
            }
        }
        // Kein passender Ordner: die Instanz selbst
        foreach ($targets as $target) {
            $id = IPS_GetParent($target);
            if ($id > 0 && $id !== $optimizer && IPS_InstanceExists($id)) {
                return $id;
            }
        }
        return 0;
    }

    private function ReadDeviceValues(int $root, array $used, array $device, array &$structure): array
    {
        $entries = [];
        $showHidden = $this->ReadPropertyBoolean('ShowHidden');
        $read = function (int $parentID, string $instance) use (&$read, &$entries, &$structure, $showHidden)
        {
            $structure['containers'][] = $parentID;
            $children = [];
            foreach (IPS_GetChildrenIDs($parentID) as $id) {
                $children[] = [IPS_GetObject($id)['ObjectPosition'], $id];
            }
            sort($children);
            foreach ($children as [, $id]) {
                $object = IPS_GetObject($id);
                if ($object['ObjectIsHidden'] && !$showHidden) {
                    continue;
                }
                if (in_array($object['ObjectType'], [self::OT_VARIABLE, self::OT_LINK], true)) {
                    $label = trim(IPS_GetName($id));
                    // KNX-Instanzen nennen ihre Variable oft nur "Wert" oder "Value"
                    if ($instance !== '' && preg_match('/^(wert|value|status|state)\s*\d*$/iu', $label)) {
                        $label = $instance;
                    }
                    $entries[] = [$id, $object['ObjectType'] === self::OT_LINK ? (int) IPS_GetLink($id)['TargetID'] : $id, $label];
                } elseif ($object['ObjectType'] === self::OT_INSTANCE && $instance === '') {
                    $read($id, trim((string) $object['ObjectName']));
                }
            }
        };
        $read($root, IPS_InstanceExists($root) ? IPS_GetName($root) : '');

        $measured = in_array('usage', array_column($device['nodes'], 'role'), true);
        $nodes = [];
        $taken = [];
        foreach ($entries as [$id, $target, $label]) {
            if (in_array($target, $used, true) || !IPS_VariableExists($target) || count($nodes) >= 60) {
                continue;
            }
            $used[] = $target;
            $node = $this->BuildNode('w' . $id, $target, $label, true);
            if ($node === null) {
                continue;
            }
            $this->SplitUnit($node, $label);
            // "Heizstab Stufe" in der Karte "Heizstab" heißt nur "Stufe"
            $short = trim((string) preg_replace('/^' . preg_quote($device['source'], '/') . '[\s:_-]+/iu', '', $node['label']));
            $node['label'] = $short !== '' ? $short : $node['label'];
            $role = self::ValueRole($label, $node, $measured);
            if ($role !== '' && !isset($taken[$role])) {
                $taken[$role] = true;
                $node['role'] = $role;
                if ($role === 'wbPower') {
                    $node['pf'] = self::WattFactor($node['suf']) ?? 1.0;
                }
                if ($role === 'hCounter' && !preg_match('/zähler/iu', $node['label'])) {
                    $node['label'] .= ' (Zähler)';
                }
            }
            $nodes[] = $node;
        }
        return self::SortByRole($nodes, ['hTemp', 'hTemp2', 'hStage', 'wbPower', 'hCounter']);
    }

    /** Bedeutung eines Gerätewerts am Namen und an der Einheit erkennen; Unbekanntes erscheint als weiterer Wert */
    private static function ValueRole(string $name, array $node, bool $measured): string
    {
        $name = mb_strtolower($name);
        $unit = trim($node['suf']);
        if ($node['type'] === 3) {
            return preg_match('/diagnose|fehler|error|störung|status/u', $name) ? 'hDiag' : '';
        }
        if ($node['type'] === 0) {
            return '';
        }
        if ($unit === '°C' || preg_match('/temperatur|temperature/u', $name)) {
            return preg_match('/boiler|speicher|wasser|puffer|tank/u', $name) ? 'hTemp' : 'hTemp2';
        }
        if (preg_match('/stufe|stage/u', $name)) {
            return 'hStage';
        }
        if (in_array($unit, ['Wh', 'kWh', 'MWh'], true)) {
            return 'hCounter';
        }
        if (!$measured && self::WattFactor($unit) !== null && preg_match('/leistung|power/u', $name) && !preg_match('/soll|anforderung|max|min\b|setpoint|target/u', $name)) {
            return 'wbPower';
        }
        return '';
    }

    /** Einheit steht bei manchen Geräten (auch) im Namen, z. B. "aktuelle Leistung (kW)" */
    private function SplitUnit(array &$node, string $name): void
    {
        if (preg_match('/^(.*\S)\s*\((k?Wh?|MWh?|A|V|°C|%)\)$/u', $name, $match)) {
            $node['label'] = $match[1];
            if (trim($node['suf']) === '') {
                $node['suf'] = ' ' . $match[2];
            }
        }
    }

    /** Wichtiges zuerst, unbekannte Werte in der Reihenfolge des Objektbaums dahinter */
    private static function SortByRole(array $nodes, array $roles): array
    {
        $order = array_flip($roles);
        usort($nodes, function ($a, $b) use ($order)
        {
            return ($order[$a['role']] ?? 99) <=> ($order[$b['role']] ?? 99);
        });
        return $nodes;
    }

    private function ReadWallbox(int $parentID, array $used): array
    {
        $children = [];
        foreach (IPS_GetChildrenIDs($parentID) as $id) {
            $object = IPS_GetObject($id);
            if (in_array($object['ObjectType'], [self::OT_VARIABLE, self::OT_LINK], true)
                && (!$object['ObjectIsHidden'] || $this->ReadPropertyBoolean('ShowHidden'))) {
                $children[] = [$object['ObjectPosition'], $id, $object['ObjectType']];
            }
        }
        sort($children);
        $nodes = [];
        $taken = [];
        foreach ($children as [, $id, $type]) {
            $target = $type === self::OT_LINK ? (int) IPS_GetLink($id)['TargetID'] : $id;
            if (in_array($target, $used, true) || !IPS_VariableExists($target)) {
                continue;
            }
            $name = trim(IPS_GetName($id));
            $node = $this->BuildNode('w' . $id, $target, $name, true);
            if ($node === null) {
                continue;
            }
            $this->SplitUnit($node, $name);
            $role = self::WallboxRole($name, $node);
            if ($role !== '' && !isset($taken[$role])) {
                $taken[$role] = true;
                $node['role'] = $role;
                if ($role === 'wbPower') {
                    $node['pf'] = self::WattFactor($node['suf']) ?? 1.0;
                }
            }
            $nodes[] = $node;
        }
        return self::SortByRole($nodes, ['wbStatus', 'wbPower', 'wbI1', 'wbI2', 'wbI3', 'wbU1', 'wbU2', 'wbU3', 'wbEnergy', 'wbTime', 'wbSession', 'wbLimit', 'wbEnd']);
    }

    /** Bedeutung einer Wallbox-Variable am Namen erkennen; Unbekanntes erscheint als weiterer Wert */
    private static function WallboxRole(string $name, array $node): string
    {
        $name = mb_strtolower($name);
        $number = in_array($node['type'], [1, 2], true);
        $unit = trim($node['suf']);
        $target = preg_match('/soll|vorgabe|max|min\b|limit|grenze|setpoint|target/u', $name) === 1;
        if (preg_match('/abbruch|stop ?reason|beendigungsgrund/u', $name)) {
            return 'wbEnd';
        }
        if (preg_match('/befehl|command/u', $name)) {
            return '';
        }
        if ($node['type'] !== 2 && preg_match('/^(lade)?(status|zustand)|(lade|wallbox|charg\w*|station|plug|stecker)[ _-]?(status|zustand|state)$/u', $name)) {
            return 'wbStatus';
        }
        if (!$number) {
            return '';
        }
        if (preg_match('/^(strom|spannung|current|voltage)\b.*?l?\s?([123])\b/u', $name, $match) && !$target) {
            return (in_array($match[1], ['strom', 'current'], true) ? 'wbI' : 'wbU') . $match[2];
        }
        if (!$target && self::WattFactor($unit) !== null && preg_match('/leistung|power/u', $name)) {
            return 'wbPower';
        }
        if (in_array($unit, ['Wh', 'kWh'], true) && !preg_match('/gesamt|total|zähler|meter/u', $name)) {
            return 'wbEnergy';
        }
        if (preg_match('/^ladezeit|^ladedauer|charging ?time/u', $name)) {
            return 'wbTime';
        }
        if (preg_match('/sitzung|session/u', $name)) {
            return 'wbSession';
        }
        if ($unit === 'A' && preg_match('/ladestrom|charging ?current/u', $name)) {
            return 'wbLimit';
        }
        return '';
    }

    /**
     * Statustext der Wallbox deuten: free (kein Auto), plugged (angeschlossen), charging (lädt), fault oder
     * '' (unklar, dann zeigt die Kachel den Originaltext). Eigene Zuordnungen aus dem Formular haben Vorrang.
     */
    private function PlugClass(string $text): string
    {
        $text = mb_strtolower(trim($text));
        foreach ($this->ReadList('PlugStates') as $row) {
            if ($text !== '' && mb_strtolower(trim((string) ($row['Text'] ?? ''))) === $text) {
                return (string) ($row['State'] ?? '');
            }
        }
        $patterns = [
            'fault'    => '/fehler|error|fault|störung|gestört|defekt|nicht verfügbar|unavailable|außer betrieb|offline/u',
            'free'     => '/nicht (verbunden|angeschlossen|eingesteckt|gesteckt)|kein (ev|auto|fahrzeug|e-fahrzeug)|not connected|unplugged|disconnected|getrennt|verfügbar|available|\bfrei\b|^(ladepunkt |ladestation |wallbox |station )?bereit$|^idle$/u',
            'plugged'  => '/beendet|pausiert|pause|unterbrochen|angehalten|abgeschlossen|warte|gestoppt|suspended|finish|complete|(lädt|laden|charging) (nicht|not)|not charging|nicht (am )?laden/u',
            'charging' => '/\blädt\b|\bladen\b(?<!zum laden)|ladevorgang|ladung (aktiv|läuft)|\bcharging\b/u',
            'plugged2' => '/verbunden|angeschlossen|eingesteckt|gesteckt|connected|plugged/u'
        ];
        foreach ($patterns as $class => $pattern) {
            if (preg_match($pattern, $text)) {
                return rtrim($class, '2');
            }
        }
        return '';
    }

    private static function WattFactor(string $suffix): ?float
    {
        $factors = ['W' => 1.0, 'kW' => 1000.0, 'MW' => 1000000.0];
        return $factors[trim($suffix)] ?? null;
    }

    /** Quellvariable des Optimierers: Überschuss/Defizit oder absolut verfügbare Leistung */
    private function BuildSource(array $config): ?array
    {
        $select = $this->ReadPropertyString('SourceSelect');
        if ($select === 'off') {
            return null;
        }
        $deficit = null;
        if ($select === 'auto') {
            $mode = strtolower((string) ($config['SourceMode'] ?? '')) === 'relative' ? 'relative' : 'absolute';
            $id = (int) ($config['SourceID'] ?? 0);
            $sign = (int) ($config['SourceInvert'] ?? 1) === -1 ? -1 : 1;
            if ($mode === 'relative' && !empty($config['IndividualDeficitVariable'])) {
                $sign = 1;
                $deficit = $this->BuildNode('s2', (int) ($config['DeficitID'] ?? 0), 'Defizit', true);
            }
        } else {
            $mode = $select;
            $id = $this->ReadPropertyInteger('SourceVariable');
            $sign = $this->ReadPropertyBoolean('SourceInvert') ? -1 : 1;
        }
        $source = $this->BuildNode('s1', $id, $mode === 'relative' ? 'Überschuss' : 'Verfügbare Leistung', true);
        if ($source === null || !in_array($source['type'] ?? -1, [1, 2], true)) {
            return null;
        }
        $nodes = [$source];
        if ($deficit !== null) {
            $nodes[] = $deficit;
        }
        foreach ($nodes as &$node) {
            $node['pf'] = self::WattFactor($node['suf']) ?? 1.0;
        }
        unset($node);
        return ['mode' => $mode, 'sign' => $sign, 'nodes' => $nodes];
    }

    /** Selbst eingetragene Variablen: allgemein, bei einem vorhandenen Gerät oder als eigenes Gerät */
    private function AddExtras(array &$structure): void
    {
        foreach ($this->ReadList('Extras') as $index => $row) {
            $id = (int) ($row['VariableID'] ?? 0);
            $label = trim((string) ($row['Label'] ?? ''));
            if ($label === '' && $id > 0 && IPS_ObjectExists($id)) {
                $label = IPS_GetName($id);
            }
            $node = $this->BuildNode('x' . $index, $id, $label, empty($row['Control']));
            if ($node === null) {
                continue;
            }
            $node['role'] = in_array($row['Role'] ?? '', ['usage', 'soc', 'status'], true) ? $row['Role'] : '';
            $name = trim((string) ($row['Device'] ?? ''));
            if ($name === '') {
                $structure['general'][] = $node;
                continue;
            }
            foreach ($structure['devices'] as &$device) {
                if ($device['source'] === $name) {
                    $device['nodes'][] = $node;
                    continue 2;
                }
            }
            unset($device);
            $structure['devices'][] = [
                'key'  => 'd' . substr(md5($name . '|x'), 0, 10), 'source' => $name, 'name' => $name, 'kind' => '',
                'icon' => $this->GuessIcon($name, ''), 'max' => 0.0, 'phases' => 0, 'ampere' => false, 'invert' => false, 'nodes' => [$node]
            ];
        }
    }

    // ---------------------------------------------------------------------
    //  Einzelner Eintrag: Bedienelement aus Darstellung bzw. Profil ableiten
    // ---------------------------------------------------------------------

    private function BuildNode(string $key, int $target, string $label, bool $locked): ?array
    {
        if ($target <= 0 || !IPS_ObjectExists($target)) {
            return null;
        }
        $node = ['o' => $key, 'id' => $target, 'role' => '', 'label' => $label, 'ctl' => 'value', 'edit' => false, 'log' => false];
        if (IPS_MediaExists($target)) {
            $node['ctl'] = 'media';
            return $node;
        }
        if (!IPS_VariableExists($target)) {
            return null;
        }
        $node = array_merge($node, $this->Describe($target));
        $node['edit'] = !$locked && $this->ReadPropertyBoolean('AllowControl')
            && !IPS_GetObject($target)['ObjectIsDisabled'] && HasAction($target);
        if ($node['edit'] && $node['ctl'] === 'value') {
            $node['ctl'] = [0 => 'switch', 1 => 'number', 2 => 'number', 3 => 'text'][$node['type']];
        }
        $archiveID = $this->GetArchiveID();
        $node['log'] = $archiveID > 0 && in_array($node['type'], [1, 2], true)
            && in_array($node['ctl'], ['slider', 'number', 'value'], true) && AC_GetLoggingStatus($archiveID, $target);
        return $node;
    }

    private function Describe(int $id): array
    {
        $variable = IPS_GetVariable($id);
        $d = ['type' => $variable['VariableType'], 'ctl' => 'value', 'opts' => [], 'min' => null, 'max' => null, 'step' => 0,
            'dig' => $variable['VariableType'] === 2 ? 1 : 0, 'pre' => '', 'suf' => '', 'pct' => false];

        $p = $this->GetPresentation($id, $variable);
        $guid = strtoupper((string) ($p['PRESENTATION'] ?? ''));
        $d['pre'] = (string) ($p['PREFIX'] ?? '');
        $d['suf'] = (string) ($p['SUFFIX'] ?? '');
        if (is_numeric($p['DIGITS'] ?? null)) {
            $d['dig'] = (int) $p['DIGITS'];
        }
        switch ($guid) {
            case self::P_ENUM:
                $d['ctl'] = 'enum';
                $d['opts'] = self::ReadOptions($p['OPTIONS'] ?? []);
                break;
            case self::P_SLIDER:
            case self::P_SHUTTER:
                $d['ctl'] = 'slider';
                $d['min'] = (float) ($p['MIN'] ?? 0);
                $d['max'] = (float) ($p['MAX'] ?? 100);
                $d['step'] = (float) ($p['STEP_SIZE'] ?? 1);
                $d['pct'] = !empty($p['PERCENTAGE']);
                break;
            case self::P_SWITCH:
                $d['ctl'] = 'switch';
                break;
            case self::P_DATETIME:
                $d['ctl'] = (int) ($p['DATE'] ?? 1) === 0 ? 'time' : 'datetime';
                break;
            case self::P_DURATION:
                $d['ctl'] = (int) ($p['COUNTDOWN_TYPE'] ?? 0) === 0 ? 'duration' : 'value';
                break;
            case self::P_INPUT:
                $d['ctl'] = [0 => 'switch', 1 => 'number', 2 => 'number', 3 => 'text'][$d['type']];
                break;
            case self::P_VALUE:
                break;
            default:
                $this->DescribeProfile($d, (string) ($p['PROFILE'] ?? ''));
        }

        if ($d['ctl'] === 'slider' && !($d['max'] > $d['min'])) {
            $d['ctl'] = 'number';
            $d['min'] = $d['max'] = null;
        }
        // Kleine Ganzzahlbereiche ohne Einheit (z. B. Priorität 1 bis 3) als Auswahl
        if ($d['ctl'] === 'slider' && $d['type'] === 1 && trim($d['suf']) === '' && !$d['pct'] && $d['step'] <= 1 && $d['max'] - $d['min'] <= 11) {
            $d['ctl'] = 'enum';
            for ($i = (int) $d['min']; $i <= (int) $d['max']; $i++) {
                $d['opts'][] = [$i, (string) $i, -1];
            }
        }
        if (in_array($d['ctl'], ['slider', 'number', 'value'], true) && in_array($d['type'], [1, 2], true)
            && preg_match('/^\s*(s|sek\.?|sekunden|sec|seconds)\s*$/iu', $d['suf'])) {
            $d['ctl'] = 'duration';
        }
        return $d;
    }

    /** Aktuelle Darstellung; vor Symcon 8.0 gibt es nur Profile */
    private function GetPresentation(int $id, array $variable): array
    {
        if (function_exists('IPS_GetVariablePresentation')) {
            $p = @IPS_GetVariablePresentation($id);
            if (is_array($p) && isset($p['PRESENTATION'])) {
                return $p;
            }
        }
        foreach (['VariableCustomPresentation', 'VariablePresentation'] as $field) {
            if (!empty($variable[$field]['PRESENTATION'])) {
                return $variable[$field];
            }
        }
        $profile = $variable['VariableCustomProfile'] !== '' ? $variable['VariableCustomProfile'] : $variable['VariableProfile'];
        return ['PRESENTATION' => self::P_LEGACY, 'PROFILE' => $profile];
    }

    private function DescribeProfile(array &$d, string $name): void
    {
        if ($d['type'] === 0) {
            $d['ctl'] = 'switch';
        }
        if ($name === '~UnixTimestampTime') {
            $d['ctl'] = 'time';
            return;
        }
        if ($name === '~UnixTimestamp' || $name === '~UnixTimestampDate') {
            $d['ctl'] = 'datetime';
            return;
        }
        if ($name === '' || !IPS_VariableProfileExists($name)) {
            return;
        }
        $profile = IPS_GetVariableProfile($name);
        $d['pre'] = (string) $profile['Prefix'];
        $d['suf'] = (string) $profile['Suffix'];
        $d['dig'] = (int) $profile['Digits'];
        foreach ($profile['Associations'] as $association) {
            $value = $association['Value'];
            $d['opts'][] = [$d['type'] === 1 ? (int) $value : $value, (string) $association['Name'], (int) $association['Color']];
        }
        if ($d['type'] === 0 || $d['type'] === 3) {
            if ($d['type'] === 3 && count($d['opts']) > 1) {
                $d['ctl'] = 'enum';
            }
            return;
        }
        $step = (float) $profile['StepSize'];
        $min = (float) $profile['MinValue'];
        $max = (float) $profile['MaxValue'];
        // Assoziationen sind nur dann eine Auswahl, wenn sie nicht bloß Bereiche eines Reglers beschriften
        $values = $step > 0 ? ($max - $min) / $step + 1 : 0;
        if (count($d['opts']) > 1 && ($step == 0.0 || $values <= count($d['opts']))) {
            $d['ctl'] = 'enum';
            return;
        }
        if ($max > $min) {
            $d['ctl'] = 'slider';
            $d['min'] = $min;
            $d['max'] = $max;
            $d['step'] = $step > 0 ? $step : ($d['type'] === 1 ? 1 : 10 ** -$d['dig']);
            $d['pct'] = trim($d['suf']) === '%' && !($min == 0.0 && $max == 100.0);
        }
        $d['opts'] = [];
    }

    private static function ReadOptions($options): array
    {
        $options = is_string($options) ? json_decode($options, true) : $options;
        $result = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (is_array($option) && array_key_exists('Value', $option)) {
                $color = $option['Color'] ?? -1;
                $result[] = [$option['Value'], (string) ($option['Caption'] ?? $option['Value']), is_int($color) ? $color : -1];
            }
        }
        return $result;
    }

    // ---------------------------------------------------------------------
    //  Live-Werte
    // ---------------------------------------------------------------------

    /** Ab 1 s nach dem letzten Update sofort senden, sonst bündeln (höchstens 1 Update je Sekunde) */
    private function ScheduleFlush(): void
    {
        if ($this->GetBuffer('FlushPending') === '1') {
            return;
        }
        $wait = (int) $this->GetBuffer('LastFlush') + 1000 - (int) round(microtime(true) * 1000);
        if ($wait <= 0) {
            $this->Broadcast(false);
            return;
        }
        $this->SetBuffer('FlushPending', '1');
        $this->SetTimerInterval('FlushUpdate', $wait);
    }

    /** An alle offenen Kacheln senden: kompletter Zustand oder nur geänderte Werte. Ohne Änderung wird nichts gesendet. */
    private function Broadcast(bool $full): void
    {
        $lock = 'EOK_' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($lock, 2000);
        try {
            $structure = $this->GetStructure();
            $values = $this->ReadValues($structure);
            $this->SetBuffer('LastFlush', (string) (int) round(microtime(true) * 1000));
            $old = json_decode($this->GetBuffer('Sent'), true);
            if ($full || !is_array($old)) {
                $message = $this->BuildState($structure, $values);
            } else {
                $changed = [];
                // Vergleich über JSON, damit 5.0 und 5 nach dem Zwischenspeichern gleich bleiben
                foreach ($values as $key => $value) {
                    if (!isset($old[$key]) || json_encode($old[$key]) !== json_encode(json_decode((string) json_encode($value), true))) {
                        $changed[$key] = $value;
                    }
                }
                if (count($changed) === 0) {
                    return;
                }
                $message = ['type' => 'values', 'v' => (object) $changed] + $this->Clock();
            }
            $this->SetBuffer('Sent', (string) json_encode((object) $values));
            $this->UpdateVisualizationValue(json_encode($message));
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($lock);
            }
        }
    }

    private function Clock(): array
    {
        return ['nowMs' => (int) round(microtime(true) * 1000), 'tz' => (int) date('Z'), 'zone' => date_default_timezone_get()];
    }

    private function BuildState(array $structure, array $values): array
    {
        return [
            'type' => 'state',
            'cfg'  => [
                'title' => $this->ReadPropertyBoolean('ShowTitle') ? $this->ReadPropertyString('Title') : '',
                'found' => $structure['optimizer'] > 0
            ],
            'general' => $structure['general'],
            'source'  => $structure['source'],
            'devices' => $structure['devices'],
            'v'       => (object) $values
        ] + $this->Clock();
    }

    /** Werte je Eintrag: [Rohwert, formatierter Text, Zeitpunkt der letzten Änderung] */
    private function ReadValues(array $structure): array
    {
        $values = [];
        foreach ($this->AllNodes($structure) as $entry) {
            $node = $entry[1];
            $id = $node['id'];
            if ($node['ctl'] === 'media') {
                if (IPS_MediaExists($id)) {
                    $media = IPS_GetMedia($id);
                    $values[$node['o']] = [(int) $media['MediaSize'], '', (int) $media['MediaUpdated']];
                }
                continue;
            }
            if (!IPS_VariableExists($id)) {
                continue;
            }
            $value = GetValue($id);
            if (is_float($value)) {
                $value = is_finite($value) ? round($value, 4) : null;
            }
            try {
                $text = (string) @GetValueFormatted($id);
            } catch (Throwable $e) {
                $text = is_bool($value) ? ($value ? 'Ein' : 'Aus') : (string) $value;
            }
            $values[$node['o']] = [$value, $text, (int) IPS_GetVariable($id)['VariableChanged']];
            if ($node['role'] === 'wbStatus') {
                $values[$node['o']][] = $this->PlugClass($text);
            }
        }
        foreach ($this->EnergySummary($structure) as $key => $energy) {
            $values['e:' . $key] = [$energy, '', 0];
        }
        return $values;
    }

    // ---------------------------------------------------------------------
    //  Bedienung
    // ---------------------------------------------------------------------

    private function FindNode(string $key): ?array
    {
        foreach ($this->AllNodes($this->GetStructure()) as $entry) {
            if ($entry[1]['o'] === $key) {
                return $entry[1];
            }
        }
        return null;
    }

    /** Schaltet nur Einträge, die gerade angezeigt werden und bedienbar sind */
    private function ExecuteSet(array $request): array
    {
        $answer = ['type' => 'ack', 'rid' => (string) ($request['rid'] ?? ''), 'o' => (string) ($request['o'] ?? ''), 'ok' => false, 'msg' => ''];
        $node = $this->FindNode($answer['o']);
        if ($node === null || !$node['edit'] || !$this->ReadPropertyBoolean('AllowControl')) {
            $answer['msg'] = 'Dieser Wert ist nicht bedienbar.';
            return $answer;
        }
        $value = $this->ConvertInput($node, $request['value'] ?? null);
        if ($value === null) {
            $answer['msg'] = 'Ungültiger Wert für „' . $node['label'] . '“.';
            return $answer;
        }
        ob_start();
        try {
            $answer['ok'] = @RequestAction($node['id'], $value) !== false;
        } catch (Throwable $e) {
            $answer['msg'] = $e->getMessage();
        }
        $output = trim(strip_tags((string) ob_get_clean()));
        if (!$answer['ok']) {
            $answer['msg'] = $answer['msg'] ?: ($output ?: 'Symcon hat die Aktion abgelehnt.');
            $this->SendDebug('Set', json_encode([$node['id'], $value, $answer['msg']]), 0);
        }
        return $answer;
    }

    private function ConvertInput(array $node, $value)
    {
        if ($value === null || is_array($value)) {
            return null;
        }
        if ($node['ctl'] === 'enum') {
            foreach ($node['opts'] as $option) {
                if ((string) json_encode($option[0]) === (string) json_encode($value) || (is_numeric($value) && is_numeric($option[0]) && (float) $value === (float) $option[0])) {
                    return $this->CastValue($node['type'], $option[0]);
                }
            }
            return null;
        }
        if ($node['ctl'] === 'time') {
            // Nächster Zeitpunkt mit dieser Uhrzeit (heute oder morgen)
            if (!is_string($value) || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)/', $value, $m)) {
                return null;
            }
            $time = mktime((int) $m[1], (int) $m[2], 0);
            return $this->CastValue($node['type'], $time > time() ? $time : mktime((int) $m[1], (int) $m[2], 0, (int) date('n'), (int) date('j') + 1));
        }
        if ($node['ctl'] === 'datetime') {
            $time = is_string($value) ? strtotime($value) : false;
            return $time === false ? null : $this->CastValue($node['type'], $time);
        }
        if (in_array($node['type'], [1, 2], true)) {
            if (!is_numeric($value)) {
                return null;
            }
            $value = (float) $value;
            if ($node['min'] !== null && $node['max'] !== null) {
                $value = max((float) $node['min'], min((float) $node['max'], $value));
            }
        }
        return $this->CastValue($node['type'], $value);
    }

    private function CastValue(int $type, $value)
    {
        switch ($type) {
            case 0:
                return (bool) $value;
            case 1:
                return (int) round((float) $value);
            case 2:
                return (float) $value;
            default:
                return (string) $value;
        }
    }

    private function BuildMedia(array $request): array
    {
        $answer = ['type' => 'media', 'rid' => (string) ($request['rid'] ?? ''), 'o' => (string) ($request['o'] ?? '')];
        $node = $this->FindNode($answer['o']);
        if ($node === null || $node['ctl'] !== 'media' || !IPS_MediaExists($node['id'])) {
            return $answer + ['error' => 'Die Datei ist nicht mehr vorhanden.'];
        }
        $media = IPS_GetMedia($node['id']);
        $content = (string) @IPS_GetMediaContent($node['id']);
        if ($content === '') {
            return $answer + ['error' => 'Die Datei ist noch leer.'];
        }
        if (strlen($content) > self::MEDIA_LIMIT * 4 / 3) {
            return $answer + ['error' => 'Die Datei ist größer als 2 MB. Bitte über die Konsole öffnen.'];
        }
        $ext = strtolower(pathinfo((string) $media['MediaFile'], PATHINFO_EXTENSION));
        return $answer + ['ext' => $ext === '' ? 'txt' : $ext, 'updated' => (int) $media['MediaUpdated'], 'data' => $content];
    }

    // ---------------------------------------------------------------------
    //  Verläufe
    // ---------------------------------------------------------------------

    private function GetArchiveID(): int
    {
        $list = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        return count($list) > 0 ? $list[0] : 0;
    }

    private function BuildHistory(array $request): array
    {
        $key = (string) ($request['key'] ?? '');
        $range = (string) ($request['range'] ?? 'day');
        $offset = min(0, (int) ($request['offset'] ?? 0));

        [$range, $from, $to] = self::RangeBounds($range, $offset);
        $response = ['type' => 'history', 'rid' => $request['rid'] ?? null, 'key' => $key, 'range' => $range, 'offset' => $offset,
            'from' => $from, 'to' => $to, 'series' => []];

        $archiveID = $this->GetArchiveID();
        if ($archiveID === 0) {
            return $response + ['error' => 'Kein Archiv vorhanden.'];
        }
        $structure = $this->GetStructure();
        $nodes = [];
        $sign = 1;
        if ($key === 'total') {
            $nodes = $structure['general'];
        } elseif ($key === 'source' && $structure['source'] !== null) {
            $nodes = $structure['source']['nodes'];
            $sign = $structure['source']['sign'];
        } else {
            foreach ($structure['devices'] as $device) {
                if ($device['key'] === $key) {
                    $nodes = array_merge($device['nodes'], $device['wb'] ?? []);
                }
            }
        }
        $nodes = array_values(array_filter($nodes, function ($node)
        {
            return !empty($node['log']) && IPS_VariableExists($node['id']);
        }));
        $order = ['usage' => 0, 'wbPower' => 1, 'hTemp' => 2, 'status' => 3, 'soc' => 4];
        usort($nodes, function ($a, $b) use ($order)
        {
            return ($order[$a['role']] ?? 9) <=> ($order[$b['role']] ?? 9);
        });
        if (count($nodes) === 0) {
            return $response + ['error' => 'Für diesen Eintrag wird keine Variable im Archiv aufgezeichnet.'];
        }
        $energy = false;
        foreach ($nodes as $node) {
            // Zählervariablen (z. B. "Heizstab Energie"): Zuwachs je Stunde bzw. Tag statt Mittelwert
            if (AC_GetAggregationType($archiveID, $node['id']) === 1) {
                $unit = trim($node['suf']);
                $response['series'][] = [
                    'name' => $node['label'], 'role' => 'counter', 'kind' => 'bar', 'unit' => $unit === 'Wh' ? 'kWh' : $unit, 'dig' => max(1, $node['dig']),
                    'points' => $this->SlotPoints($archiveID, $node['id'], $unit === 'Wh' ? 0.001 : 1.0, $range, $from, $to, true)
                ];
                continue;
            }
            $isPower = isset($node['pf']) || self::WattFactor($node['suf']) !== null;
            $factor = $isPower ? ($node['pf'] ?? self::WattFactor($node['suf'])) * $sign : 1.0;
            $response['series'][] = [
                'name' => $node['label'], 'role' => $node['role'], 'kind' => 'line', 'unit' => $isPower ? 'W' : trim($node['suf']), 'dig' => $node['dig'],
                'points' => $this->LinePoints($archiveID, $node['id'], (float) $factor, $range, $from, $to)
            ];
            // Energie des Geräts aus der gemessenen bzw. geschalteten Leistung
            if ($isPower && !$energy && in_array($node['role'], ['usage', 'wbPower', 'status'], true)) {
                $energy = true;
                $response['series'][] = [
                    'name' => $node['role'] !== 'status' ? 'Energie' : 'Energie (aus Sollwert)', 'role' => 'energy', 'kind' => 'bar', 'unit' => 'kWh', 'dig' => 2,
                    'points' => $this->SlotPoints($archiveID, $node['id'], (float) $factor, $range, $from, $to, false)
                ];
            }
        }
        return $response;
    }

    /** Ø mit Min/Max: Minuten (Stunde), 5 Minuten (Tag), Stunden (Woche/Monat) bzw. Tage (Jahr) */
    private function LinePoints(int $archiveID, int $id, float $factor, string $range, int $from, int $to): array
    {
        $values = @AC_GetAggregatedValues($archiveID, $id, ['hour' => self::AGG_1MIN, 'day' => self::AGG_5MIN, 'year' => self::AGG_DAY][$range] ?? self::AGG_HOUR, $from, $to - 1, 0);
        $points = [];
        foreach (is_array($values) ? $values : [] as $row) {
            $a = (float) $row['Min'] * $factor;
            $b = (float) $row['Max'] * $factor;
            $points[] = [(int) $row['TimeStamp'], round((float) $row['Avg'] * $factor, 3), round(min($a, $b), 3), round(max($a, $b), 3)];
        }
        usort($points, function ($a, $b)
        {
            return $a[0] <=> $b[0];
        });
        return $points;
    }

    /** Zeitraum in Ortszeit: Stunde, Tag, Woche (ab Montag), Monat oder Jahr */
    private static function RangeBounds(string $range, int $offset): array
    {
        $y = (int) date('Y');
        $m = (int) date('n');
        $d = (int) date('j');
        switch ($range) {
            case 'hour':
                // Volle Stunde über die Sekunden, damit die doppelte Stunde der Zeitumstellung stimmt
                $from = time() - (int) date('i') * 60 - (int) date('s') + 3600 * $offset;
                return [$range, $from, $from + 3600];
            case 'week':
                $monday = $d - (int) date('N') + 1 + 7 * $offset;
                return [$range, mktime(0, 0, 0, $m, $monday, $y), mktime(0, 0, 0, $m, $monday + 7, $y)];
            case 'month':
                return [$range, mktime(0, 0, 0, $m + $offset, 1, $y), mktime(0, 0, 0, $m + $offset + 1, 1, $y)];
            case 'year':
                return [$range, mktime(0, 0, 0, 1, 1, $y + $offset), mktime(0, 0, 0, 1, 1, $y + $offset + 1)];
            default:
                return ['day', mktime(0, 0, 0, $m, $d + $offset, $y), mktime(0, 0, 0, $m, $d + $offset + 1, $y)];
        }
    }

    /** Beginn des Balkens, in den ein Zeitpunkt fällt: 5 Minuten, Stunde, Tag oder Monat */
    private static function SlotStart(int $time, string $range): int
    {
        switch ($range) {
            case 'hour':
                return $time - $time % 300;
            case 'day':
                return $time - (int) date('i', $time) * 60 - (int) date('s', $time);
            case 'year':
                return mktime(0, 0, 0, (int) date('n', $time), 1, (int) date('Y', $time));
            default:
                return mktime(0, 0, 0, (int) date('n', $time), (int) date('j', $time), (int) date('Y', $time));
        }
    }

    /**
     * Hinweis: Das Archiv liefert nur ganze Abschnitte. $to ist daher immer das Ende des Zeitraums, auch wenn es in
     * der Zukunft liegt; sonst fehlt die laufende Stunde.
     * Balken [Beginn, Summe, Höchstwert]: kWh aus der mittleren Leistung bzw. Zuwachs eines Zählers
     */
    private function SlotPoints(int $archiveID, int $id, float $factor, string $range, int $from, int $to, bool $counter): array
    {
        $level = ['hour' => self::AGG_5MIN, 'year' => self::AGG_DAY][$range] ?? self::AGG_HOUR;
        $length = [self::AGG_5MIN => 300, self::AGG_HOUR => 3600, self::AGG_DAY => 90000][$level];
        $values = @AC_GetAggregatedValues($archiveID, $id, $level, $from, $to - 1, 0);
        $sums = [];
        foreach (is_array($values) ? $values : [] as $row) {
            $start = (int) $row['TimeStamp'];
            if ($start < $from || $start >= $to) {
                continue;
            }
            $slot = self::SlotStart($start, $range);
            // Der laufende Abschnitt zählt nur bis jetzt
            $seconds = max(0, min($length, (int) ($row['Duration'] ?? $length), time() - $start));
            $amount = (float) $row['Avg'] * $factor * ($counter ? 1 : $seconds / 3600000);
            $peak = max((float) $row['Min'] * $factor, (float) $row['Max'] * $factor);
            $sums[$slot] = [($sums[$slot][0] ?? 0.0) + $amount, max($sums[$slot][1] ?? $peak, $peak)];
        }
        ksort($sums);
        $points = [];
        foreach ($sums as $start => [$sum, $peak]) {
            $points[] = [$start, round($sum, 4), round($peak, 1)];
        }
        return $points;
    }

    // ---------------------------------------------------------------------
    //  Ladehistorie und Heizhistorie
    // ---------------------------------------------------------------------

    /** Archivierte Leistung eines Geräts: gemessen, notfalls (außer bei Wallboxen) der Sollwert */
    private function PowerNode(array $device): ?array
    {
        $nodes = array_merge($device['nodes'], $device['wb'] ?? []);
        foreach ($device['own'] === 'wallbox' ? ['usage', 'wbPower'] : ['usage', 'wbPower', 'status'] as $role) {
            foreach ($nodes as $node) {
                if ($node['role'] === $role && !empty($node['log']) && isset($node['pf']) && IPS_VariableExists($node['id'])) {
                    return $node;
                }
            }
        }
        return null;
    }

    /** Energie der laufenden Stunde, heute, dieser Woche und dieses Monats; höchstens alle 5 Minuten neu */
    private function EnergySummary(array $structure): array
    {
        $archiveID = $this->GetArchiveID();
        if ($archiveID === 0) {
            return [];
        }
        $cache = json_decode($this->GetBuffer('Energy'), true);
        $cache = is_array($cache) ? $cache : [];
        $result = [];
        $keep = [];
        foreach ($structure['devices'] as $device) {
            $node = $device['own'] === 'wallbox' ? null : $this->PowerNode($device);
            if ($node === null || $node['role'] === 'status') {
                continue;
            }
            $key = $device['key'];
            $old = $cache[$key] ?? null;
            if (is_array($old) && $old['id'] === $node['id'] && time() - $old['t'] < 300 && date('YmdH', $old['t']) === date('YmdH')) {
                $keep[$key] = $old;
            } else {
                $starts = [];
                foreach (['hour', 'day', 'week', 'month'] as $range) {
                    $starts[] = self::RangeBounds($range, 0)[1];
                }
                $sums = [0.0, 0.0, 0.0, 0.0];
                foreach ($this->SlotPoints($archiveID, $node['id'], (float) $node['pf'], 'day', min($starts), self::RangeBounds('day', 0)[2], false) as $point) {
                    foreach ($starts as $index => $start) {
                        if ($point[0] >= $start) {
                            $sums[$index] += $point[1];
                        }
                    }
                }
                $keep[$key] = ['t' => time(), 'id' => $node['id'], 'v' => array_map(function ($sum)
                {
                    return round($sum, 3);
                }, $sums)];
            }
            $result[$key] = $keep[$key]['v'];
        }
        $this->SetBuffer('Energy', (string) json_encode((object) $keep));
        return $result;
    }

    /** Historie eines Geräts oder aller Ladepunkte ("lp"): Energie je Abschnitt, Verlauf und einzelne Vorgänge */
    private function BuildSessions(array $request): array
    {
        $key = (string) ($request['key'] ?? '');
        $offset = min(0, (int) ($request['offset'] ?? 0));
        [$range, $from, $to] = self::RangeBounds((string) ($request['range'] ?? 'month'), $offset);
        $response = ['type' => 'sessions', 'rid' => $request['rid'] ?? null, 'key' => $key, 'range' => $range, 'offset' => $offset,
            'from' => $from, 'to' => $to, 'series' => [], 'list' => [], 'slots' => [], 'hints' => []];

        $archiveID = $this->GetArchiveID();
        $devices = array_values(array_filter($this->GetStructure()['devices'], function ($device) use ($key)
        {
            return $key === 'lp' ? $device['own'] === 'wallbox' : $device['key'] === $key;
        }));
        $deadline = microtime(true) + self::RUN_SECONDS;
        $slots = [];
        $found = false;
        foreach ($devices as $device) {
            $node = $archiveID > 0 ? $this->PowerNode($device) : null;
            if ($node === null) {
                $response['hints'][] = $device['name'] . ': Die gemessene Leistung wird nicht archiviert. Bitte die Leistungsvariable im Archiv (Archive Control) aktivieren.';
                continue;
            }
            $found = true;
            $charging = $device['own'] === 'wallbox';
            $factor = (float) $node['pf'];
            if ($node['role'] === 'status') {
                $response['hints'][] = $device['name'] . ': berechnet aus dem Sollwert, weil keine gemessene Leistung archiviert ist.';
            }
            $bars = $this->SlotPoints($archiveID, $node['id'], $factor, $range, $from, $to, false);
            $response['series'][] = ['name' => $key === 'lp' ? $device['name'] : 'Energie', 'role' => 'energy', 'kind' => 'bar', 'unit' => 'kWh', 'dig' => 2, 'points' => $bars];
            foreach ($bars as [$start, $sum, $peak]) {
                $slots[$start] = [($slots[$start][0] ?? 0.0) + $sum, $slots[$start][1] ?? 0, max($slots[$start][2] ?? 0.0, $peak)];
            }
            if ($key !== 'lp') {
                $response['series'][] = ['name' => $charging ? 'Ladeleistung' : 'Leistung', 'role' => 'wbPower', 'kind' => 'line', 'unit' => 'W', 'dig' => 0,
                    'points' => $this->LinePoints($archiveID, $node['id'], $factor, $range, $from, $to)];
                foreach ($device['wb'] as $value) {
                    if (in_array($value['role'], ['hTemp', 'hStage'], true) && $value['log']) {
                        $response['series'][] = ['name' => $value['label'], 'role' => $value['role'], 'kind' => 'line', 'unit' => trim($value['suf']), 'dig' => max(1, $value['dig']),
                            'points' => $this->LinePoints($archiveID, $value['id'], 1.0, $range, $from, $to)];
                    }
                }
            }
            // Für ein ganzes Jahr wären das zu viele Rohdaten: dort nur Monatswerte
            if ($range === 'year') {
                continue;
            }
            $result = $this->FindRuns($archiveID, $node, $charging ? self::CHARGE_THRESHOLD : self::HEAT_THRESHOLD, $from, $to, $range, $deadline);
            foreach ($result['slots'] as $start => $seconds) {
                $slots[$start] = [$slots[$start][0] ?? 0.0, ($slots[$start][1] ?? 0) + $seconds, $slots[$start][2] ?? 0.0];
            }
            if ($result['coarse']) {
                $response['hints'][] = $device['name'] . ': Für einen Teil des Zeitraums liegen nur Stundenwerte vor, Beginn und Ende sind dort auf die Stunde genau.';
            }
            foreach ($this->MergeRuns($archiveID, $device, $result['runs'], $charging) as $run) {
                // Woche und Monat zählen jeden Vorgang genau einmal, und zwar bei seinem Beginn
                $inside = in_array($range, ['hour', 'day'], true) ? $run[1] > $from && $run[0] < $to : $run[0] >= $from && $run[0] < $to;
                if ($inside && $run[2] >= 60) {
                    $response['list'][] = ['name' => $device['name'], 's' => $run[0], 'e' => $run[1], 'on' => $run[2], 'kwh' => round($run[3], 3), 'max' => round($run[4]),
                        'open' => time() - $run[1] < 90];
                }
            }
        }
        if (!$found) {
            return $response + ['error' => $response['hints'][0] ?? 'Dieses Gerät gibt es nicht mehr.'];
        }
        ksort($slots);
        foreach ($slots as $start => $slot) {
            if ($slot[0] > 0.0005 || $slot[1] > 0) {
                $response['slots'][] = [$start, round($slot[0], 3), $slot[1], $slot[2]];
            }
        }
        usort($response['list'], function ($a, $b)
        {
            return $b['s'] <=> $a['s'];
        });
        $response['count'] = count($response['list']);
        $response['list'] = array_slice($response['list'], 0, self::RUN_LIMIT);
        return $response;
    }

    /**
     * Zeiten mit Leistung über der Schwelle aus den Rohdaten: [Beginn, Ende, Sekunden, kWh, Höchstwert].
     * Die Stundenwerte zeigen vorab, wo sich das Lesen der Rohdaten lohnt.
     */
    private function FindRuns(int $archiveID, array $node, float $threshold, int $from, int $to, string $range, float $deadline): array
    {
        $id = $node['id'];
        $factor = (float) $node['pf'];
        $hours = @AC_GetAggregatedValues($archiveID, $id, self::AGG_HOUR, $from - 86400, $to - 1, 0);
        $hours = is_array($hours) ? $hours : [];
        usort($hours, function ($a, $b)
        {
            return $a['TimeStamp'] <=> $b['TimeStamp'];
        });
        $blocks = [];
        foreach ($hours as $row) {
            if (max((float) $row['Min'] * $factor, (float) $row['Max'] * $factor) <= $threshold) {
                continue;
            }
            $start = (int) $row['TimeStamp'];
            $last = count($blocks) - 1;
            if ($last >= 0 && $blocks[$last]['e'] === $start) {
                $blocks[$last]['e'] = $start + 3600;
                $blocks[$last]['rows'][] = $row;
            } else {
                $blocks[] = ['s' => $start, 'e' => $start + 3600, 'rows' => [$row]];
            }
        }
        $runs = [];
        $slots = [];
        $coarse = false;
        $add = function (int $start, int $end, float $power) use (&$runs, &$slots, $range, $from, $to)
        {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last][1] === $start) {
                $runs[$last][1] = $end;
                $runs[$last][2] += $end - $start;
                $runs[$last][3] += $power * ($end - $start) / 3600000;
                $runs[$last][4] = max($runs[$last][4], $power);
            } else {
                $runs[] = [$start, $end, $end - $start, $power * ($end - $start) / 3600000, $power];
            }
            // Laufzeit auf die Balken verteilen
            for ($time = max($start, $from), $stop = min($end, $to); $time < $stop; $time = $next) {
                $slot = self::SlotStart($time, $range);
                $next = min($stop, $range === 'hour' ? $slot + 300 : ($range === 'day' ? $slot + 3600 : self::SlotStart($slot + 100800, $range)));
                $slots[$slot] = ($slots[$slot] ?? 0) + $next - $time;
            }
        };
        // Neueste zuerst, damit bei sehr vielen Daten die aktuellen Vorgänge genau sind
        foreach (array_reverse($blocks) as $block) {
            $end = min($block['e'], time());
            [$times, $values] = microtime(true) < $deadline ? $this->RawValues($archiveID, $id, $block['s'] - 3600, $end, $deadline) : [[], []];
            $count = count($times);
            if ($count === 0) {
                $coarse = true;
                foreach ($block['rows'] as $row) {
                    if ((float) $row['Avg'] * $factor > 0) {
                        $add((int) $row['TimeStamp'], min((int) $row['TimeStamp'] + 3600, time()), (float) $row['Avg'] * $factor);
                    }
                }
                continue;
            }
            // Jeder Wert gilt, bis der nächste gespeichert wurde
            for ($i = 0; $i < $count; $i++) {
                $start = max($times[$i], $block['s']);
                $stop = min($i + 1 < $count ? $times[$i + 1] : $end, $end);
                $power = $values[$i] * $factor;
                if ($power > $threshold && $stop > $start) {
                    $add($start, $stop, $power);
                }
            }
        }
        usort($runs, function ($a, $b)
        {
            return $a[0] <=> $b[0];
        });
        return ['runs' => $runs, 'slots' => $slots, 'coarse' => $coarse];
    }

    /** Rohwerte aufsteigend als [Zeiten, Werte]; das Archiv liefert höchstens 10000 je Abfrage, neueste zuerst */
    private function RawValues(int $archiveID, int $id, int $from, int $to, float $deadline): array
    {
        $times = [];
        $values = [];
        do {
            $rows = @AC_GetLoggedValues($archiveID, $id, $from, $to, 10000);
            $count = is_array($rows) ? count($rows) : 0;
            for ($i = 0; $i < $count; $i++) {
                $times[] = (int) $rows[$i]['TimeStamp'];
                $values[] = (float) $rows[$i]['Value'];
            }
            $to = $count > 0 ? end($times) - 1 : 0;
            unset($rows);
            if ($count >= 10000 && microtime(true) > $deadline) {
                return [[], []];
            }
        } while ($count >= 10000 && $to > $from);
        return [array_reverse($times), array_reverse($values)];
    }

    /**
     * Kurze Pausen gehören zum selben Vorgang (Überschussladen, Thermostat). Ist der Status der Wallbox archiviert,
     * entscheidet er: Erst wenn das Auto abgesteckt war, beginnt ein neuer Ladevorgang.
     */
    private function MergeRuns(int $archiveID, array $device, array $runs, bool $charging): array
    {
        $gap = $charging ? max(0, $this->ReadPropertyInteger('SessionGap')) * 60 : 300;
        $status = null;
        foreach ($charging ? $device['wb'] : [] as $node) {
            if ($node['role'] === 'wbStatus' && AC_GetLoggingStatus($archiveID, $node['id'])) {
                $status = $node;
            }
        }
        $result = [];
        foreach ($runs as $run) {
            $last = count($result) - 1;
            if ($last >= 0) {
                $pause = $run[0] - $result[$last][1];
                $same = $pause <= $gap;
                if ($status !== null && $pause > 60 && $pause <= 86400) {
                    $states = $this->PlugStatesBetween($archiveID, $status, $result[$last][1], $run[0]);
                    if (count($states) > 0) {
                        $same = !in_array('free', $states, true);
                    }
                }
                if ($same) {
                    $result[$last] = [$result[$last][0], $run[1], $result[$last][2] + $run[2], $result[$last][3] + $run[3], max($result[$last][4], $run[4])];
                    continue;
                }
            }
            $result[] = $run;
        }
        return $result;
    }

    private function PlugStatesBetween(int $archiveID, array $node, int $from, int $to): array
    {
        $rows = @AC_GetLoggedValues($archiveID, $node['id'], $from, $to, 200);
        $states = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $text = is_string($row['Value']) ? $row['Value'] : '';
            foreach ($node['opts'] as $option) {
                if (is_numeric($option[0]) && is_numeric($row['Value']) && (float) $option[0] === (float) $row['Value']) {
                    $text = $option[1];
                }
            }
            $states[] = $this->PlugClass((string) $text);
        }
        return $states;
    }
}
