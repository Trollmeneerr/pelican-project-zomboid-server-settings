<?php

namespace ZomboidConfigManager\Services;

class ZomboidLuaSerializer
{
    private string $src = '';
    private int $pos = 0;
    private int $len = 0;
    private string $rawLua = '';

    public function parseSandboxVars(string $lua): array
    {
        $cleaned = $this->stripComments($lua);

        if (preg_match('/SandboxVars\s*=\s*\{/m', $cleaned, $matches, PREG_OFFSET_CAPTURE)) {
            $braceStart = strpos($cleaned, '{', $matches[0][1]);
            if ($braceStart === false) {
                return [];
            }

            $this->src = $cleaned;
            $this->pos = $braceStart;
            $this->len = strlen($cleaned);

            $parsed = $this->parseTable();
            return is_array($parsed) ? $parsed : [];
        }

        return [];
    }

    public function serializeSandboxVars(array $vars): string
    {
        if (!isset($vars['VERSION'])) {
            $vars = ['VERSION' => 6] + $vars;
        } else {
            $vars['VERSION'] = (int) $vars['VERSION'];
        }

        $body = $this->serializeTable($vars, 1);

        return "SandboxVars = {\n" . $body . "}\n";
    }

    public function parseSpawnRegions(string $lua): array
    {
        $cleaned = $this->stripComments($lua);
        $regions = [];

        if (preg_match('/return\s*\{/m', $cleaned, $matches, PREG_OFFSET_CAPTURE)) {
            $braceStart = strpos($cleaned, '{', $matches[0][1]);
            if ($braceStart !== false) {
                $this->src = $cleaned;
                $this->pos = $braceStart;
                $this->len = strlen($cleaned);

                $rawTable = $this->parseTable();
                if (is_array($rawTable)) {
                    foreach ($rawTable as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $regions[] = $this->normalizeRegionEntry($entry, true);
                    }
                }
            }
        }

        if (preg_match_all('/--\s*@disabled\s*(\{[^\r\n]*\})/i', $lua, $disabledMatches)) {
            foreach ($disabledMatches[1] as $snippet) {
                $this->src = $snippet;
                $this->pos = 0;
                $this->len = strlen($snippet);
                $entry = $this->parseTable();
                if (is_array($entry) && (isset($entry['name']) || isset($entry['file']) || isset($entry['serverfile']))) {
                    $regions[] = $this->normalizeRegionEntry($entry, false);
                }
            }
        }

        return $regions;
    }

    private function normalizeRegionEntry(array $entry, bool $enabled): array
    {
        $name = (string) ($entry['name'] ?? '');
        if (isset($entry['serverfile'])) {
            return [
                'name' => $name,
                'type' => 'serverfile',
                'path' => (string) $entry['serverfile'],
                'enabled' => $enabled,
            ];
        }
        return [
            'name' => $name,
            'type' => 'file',
            'path' => (string) ($entry['file'] ?? ''),
            'enabled' => $enabled,
        ];
    }

    public function serializeSpawnRegions(array $regions): string
    {
        $lines = [
            'function SpawnRegions()',
            "\treturn {",
        ];

        foreach ($regions as $region) {
            $name = $this->escapeLuaString((string) ($region['name'] ?? ''));
            $type = ($region['type'] ?? 'file') === 'serverfile' ? 'serverfile' : 'file';
            $path = $this->escapeLuaString((string) ($region['path'] ?? ''));

            if ($name === '' && $path === '') {
                continue;
            }

            $prefix = (($region['enabled'] ?? true) === false) ? '-- @disabled ' : '';
            $lines[] = "\t\t{$prefix}{ name = \"{$name}\", {$type} = \"{$path}\" },";
        }

        $lines[] = "\t}";
        $lines[] = 'end';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * Parse <SaveName>_spawnpoints.lua into a flat list of profession spawn entries:
     * [['name' => '', 'profession' => 'unemployed', 'worldX' => 40, 'worldY' => 22, 'posX' => 67, 'posY' => 201, 'posZ' => 0], ...]
     */
    public function parseSpawnPoints(string $lua): array
    {
        $cleaned = $this->stripComments($lua, true);

        if (preg_match('/return\s*\{/m', $cleaned, $matches, PREG_OFFSET_CAPTURE)) {
            $braceStart = strpos($cleaned, '{', $matches[0][1]);
            if ($braceStart === false) {
                return [];
            }

            $this->src = $cleaned;
            $this->pos = $braceStart;
            $this->len = strlen($cleaned);
            $this->rawLua = $lua;

            try {
                $rawTable = $this->parseTable();
            } finally {
                $this->rawLua = '';
            }

            $points = [];

            if (is_array($rawTable)) {
                foreach ($rawTable as $profession => $entries) {
                    if (!is_array($entries)) {
                        continue;
                    }
                    foreach ($entries as $pt) {
                        if (!is_array($pt)) {
                            continue;
                        }
                        $name = (string) ($pt['__pzPinName'] ?? '');
                        $hasWorldX = array_key_exists('worldX', $pt);
                        $hasWorldY = array_key_exists('worldY', $pt);
                        $worldX = (int) ($pt['worldX'] ?? 0);
                        $worldY = (int) ($pt['worldY'] ?? 0);
                        $posX = (int) ($pt['posX'] ?? 0);
                        $posY = (int) ($pt['posY'] ?? 0);
                        $posZ = (int) ($pt['posZ'] ?? 0);

                        if (!$hasWorldX && $posX >= 300) {
                            $worldX = intdiv($posX, 300);
                            $posX = $posX % 300;
                        }
                        if (!$hasWorldY && $posY >= 300) {
                            $worldY = intdiv($posY, 300);
                            $posY = $posY % 300;
                        }

                        $points[] = [
                            'name' => $name,
                            'profession' => (string) $profession,
                            'worldX' => $worldX,
                            'worldY' => $worldY,
                            'posX' => $posX,
                            'posY' => $posY,
                            'posZ' => $posZ,
                            'enabled' => true,
                        ];
                    }
                }
            }

            // Parse disabled spawnpoint lines: -- @disabled { worldX = ..., ... }, -- @pin Name
            $activeProf = 'unemployed';
            foreach (preg_split('/\r?\n/', $lua) ?: [] as $line) {
                if (preg_match('/^\s*([A-Za-z0-9_]+)\s*=\s*\{/', $line, $pm) && !preg_match('/worldX\s*=/', $line)) {
                    $activeProf = $pm[1];
                    continue;
                }
                if (preg_match('/--\s*@disabled\s*(\{[^\r\n]*\})(?:[^\r\n]*?--\s*@pin\s+([^\r\n]+))?/i', $line, $dm)) {
                    $this->src = $dm[1];
                    $this->pos = 0;
                    $this->len = strlen($dm[1]);
                    $pt = $this->parseTable();
                    if (is_array($pt) && (isset($pt['worldX']) || isset($pt['posX']))) {
                        $wx = (int) ($pt['worldX'] ?? 0);
                        $wy = (int) ($pt['worldY'] ?? 0);
                        $px = (int) ($pt['posX'] ?? 0);
                        $py = (int) ($pt['posY'] ?? 0);
                        if (!array_key_exists('worldX', $pt) && $px >= 300) {
                            $wx = intdiv($px, 300);
                            $px = $px % 300;
                        }
                        if (!array_key_exists('worldY', $pt) && $py >= 300) {
                            $wy = intdiv($py, 300);
                            $py = $py % 300;
                        }
                        $points[] = [
                            'name' => trim((string) ($dm[2] ?? '')),
                            'profession' => $activeProf,
                            'worldX' => $wx,
                            'worldY' => $wy,
                            'posX' => $px,
                            'posY' => $py,
                            'posZ' => (int) ($pt['posZ'] ?? 0),
                            'enabled' => false,
                        ];
                    }
                }
            }

            return $points;
        }

        return [];
    }

    /**
     * Serialize flat spawn points list back into valid <SaveName>_spawnpoints.lua.
     */
    public function serializeSpawnPoints(array $points): string
    {
        $grouped = [];
        foreach ($points as $pt) {
            $prof = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($pt['profession'] ?? 'unemployed'));
            if ($prof === '') {
                $prof = 'unemployed';
            }
            $name = trim((string) preg_replace('/[\r\n\0]+/', ' ', (string) ($pt['name'] ?? '')));
            $grouped[$prof][] = [
                'name' => $name,
                'worldX' => (int) ($pt['worldX'] ?? 0),
                'worldY' => (int) ($pt['worldY'] ?? 0),
                'posX' => (int) ($pt['posX'] ?? 0),
                'posY' => (int) ($pt['posY'] ?? 0),
                'posZ' => (int) ($pt['posZ'] ?? 0),
                'enabled' => ($pt['enabled'] ?? true) !== false,
            ];
        }

        if (empty($grouped)) {
            $grouped['unemployed'] = [];
        }

        $lines = [
            'function SpawnPoints()',
            "\treturn {",
        ];

        foreach ($grouped as $prof => $entries) {
            $lines[] = "\t\t{$prof} = {";
            foreach ($entries as $e) {
                $prefix = (($e['enabled'] ?? true) === false) ? '-- @disabled ' : '';
                $zPart = $e['posZ'] !== 0 ? ", posZ = {$e['posZ']}" : '';
                $commentPart = $e['name'] !== '' ? " -- @pin {$e['name']}" : '';
                $lines[] = "\t\t\t{$prefix}{ worldX = {$e['worldX']}, worldY = {$e['worldY']}, posX = {$e['posX']}, posY = {$e['posY']}{$zPart} },{$commentPart}";
            }
            $lines[] = "\t\t},";
        }

        $lines[] = "\t}";
        $lines[] = 'end';
        $lines[] = '';

        return implode("\n", $lines);
    }

    private function stripComments(string $lua, bool $preserveOffsets = false): string
    {
        $out = '';
        $len = strlen($lua);
        $inStr = false;
        $quote = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $lua[$i];

            if ($inStr) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $lua[++$i];
                } elseif ($ch === $quote) {
                    $inStr = false;
                }
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $inStr = true;
                $quote = $ch;
                $out .= $ch;
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $lua[$i + 1] === '-') {
                if ($i + 3 < $len && $lua[$i + 2] === '[' && $lua[$i + 3] === '[') {
                    $end = strpos($lua, ']]', $i + 4);
                    $stop = $end === false ? $len : $end + 2;
                    if ($preserveOffsets) {
                        for ($j = $i; $j < $stop; $j++) {
                            $out .= $lua[$j] === "\n" ? "\n" : ' ';
                        }
                    }
                    if ($end === false) {
                        break;
                    }
                    $i = $end + 1;
                    continue;
                }
                $start = $i;
                while ($i < $len && $lua[$i] !== "\n") {
                    $i++;
                }
                if ($preserveOffsets) {
                    $out .= str_repeat(' ', $i - $start);
                    if ($i < $len) {
                        $out .= "\n";
                    }
                } else {
                    $out .= "\n";
                }
                continue;
            }

            $out .= $ch;
        }

        return $out;
    }

    private function extractTrailingPinName(string $lua, int $offset): string
    {
        $len = strlen($lua);
        $i = $offset;

        while ($i < $len) {
            $ch = $lua[$i];
            if ($ch === "\n" || $ch === '{' || $ch === '}') {
                return '';
            }
            if ($ch === '-' && $i + 1 < $len && $lua[$i + 1] === '-') {
                if ($i + 3 < $len && $lua[$i + 2] === '[' && $lua[$i + 3] === '[') {
                    $end = strpos($lua, ']]', $i + 4);
                    if ($end === false) {
                        return '';
                    }
                    if (str_contains(substr($lua, $i + 4, $end - ($i + 4)), "\n")) {
                        return '';
                    }
                    $i = $end + 2;
                    continue;
                }

                $commentStart = $i + 2;
                $newlinePos = strpos($lua, "\n", $commentStart);
                $rawComment = $newlinePos === false
                    ? substr($lua, $commentStart)
                    : substr($lua, $commentStart, $newlinePos - $commentStart);

                $comment = trim($rawComment);
                if ($comment === '') {
                    return '';
                }
                if (preg_match('/^@pin(?:\s+(.*))?$/i', $comment, $m)) {
                    return trim((string) ($m[1] ?? ''));
                }
                return $comment;
            }
            $i++;
        }

        return '';
    }

    private function skipWhitespace(): void
    {
        while ($this->pos < $this->len && ctype_space($this->src[$this->pos])) {
            $this->pos++;
        }
    }

    private function parseTable(int $depth = 0): array
    {
        $result = [];
        $autoIndex = 0;

        if ($this->pos >= $this->len || $this->src[$this->pos] !== '{') {
            return $result;
        }

        $this->pos++;

        while ($this->pos < $this->len) {
            $this->skipWhitespace();

            if ($this->pos >= $this->len) {
                break;
            }

            if ($this->src[$this->pos] === '}') {
                $this->pos++;
                break;
            }

            if ($this->src[$this->pos] === ',' || $this->src[$this->pos] === ';') {
                $this->pos++;
                continue;
            }

            if ($this->src[$this->pos] === '[') {
                $this->pos++;
                $this->skipWhitespace();
                $key = $this->parseValue($depth + 1);
                $this->skipWhitespace();
                if ($this->pos < $this->len && $this->src[$this->pos] === ']') {
                    $this->pos++;
                }
                $this->skipWhitespace();
                if ($this->pos < $this->len && $this->src[$this->pos] === '=') {
                    $this->pos++;
                }
                $this->skipWhitespace();
                $result[$key] = $this->parseValue($depth + 1);
                continue;
            }

            if (preg_match('/\G([A-Za-z_][A-Za-z0-9_]*)\s*=/A', $this->src, $m, 0, $this->pos)) {
                $key = $m[1];
                $this->pos += strlen($m[0]);
                $this->skipWhitespace();
                $result[$key] = $this->parseValue($depth + 1);
                continue;
            }

            $result[$autoIndex++] = $this->parseValue($depth + 1);
        }

        if ($this->rawLua !== '' && $depth === 2) {
            $result['__pzPinName'] = $this->extractTrailingPinName($this->rawLua, $this->pos);
        }

        return $result;
    }

    private function parseValue(int $depth = 0): mixed
    {
        $this->skipWhitespace();

        if ($this->pos >= $this->len) {
            return null;
        }

        $ch = $this->src[$this->pos];

        if ($ch === '{') {
            return $this->parseTable($depth);
        }

        if ($ch === '"' || $ch === "'") {
            return $this->parseString($ch);
        }

        if (preg_match('/\G(true|false|nil|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/A', $this->src, $m, 0, $this->pos)) {
            $token = $m[1];
            $this->pos += strlen($token);

            if ($token === 'true') {
                return true;
            }
            if ($token === 'false') {
                return false;
            }
            if ($token === 'nil') {
                return null;
            }
            return str_contains($token, '.') || stripos($token, 'e') !== false
                ? (float) $token
                : (int) $token;
        }

        $start = $this->pos;
        while ($this->pos < $this->len && !in_array($this->src[$this->pos], [',', ';', '}', "\n"], true)) {
            $this->pos++;
        }

        return trim(substr($this->src, $start, $this->pos - $start));
    }

    private function parseString(string $quote): string
    {
        $this->pos++;
        $str = '';

        while ($this->pos < $this->len) {
            $ch = $this->src[$this->pos++];
            if ($ch === '\\' && $this->pos < $this->len) {
                $next = $this->src[$this->pos++];
                $str .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '\\' => '\\',
                    '"' => '"',
                    "'" => "'",
                    default => $next,
                };
                continue;
            }
            if ($ch === $quote) {
                break;
            }
            $str .= $ch;
        }

        return $str;
    }

    private function serializeTable(array $table, int $depth): string
    {
        $indent = str_repeat("\t", $depth);
        $lines = [];
        $isList = array_is_list($table);

        foreach ($table as $key => $value) {
            if ($value === null) {
                continue;
            }

            $prefix = '';
            if (!$isList) {
                if (is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                    $prefix = "{$key} = ";
                } else {
                    $escapedKey = $this->escapeLuaString((string) $key);
                    $prefix = "[\"{$escapedKey}\"] = ";
                }
            }

            if (is_array($value)) {
                $nested = $this->serializeTable($value, $depth + 1);
                $lines[] = "{$indent}{$prefix}{\n{$nested}{$indent}},";
            } elseif (is_bool($value)) {
                $lines[] = "{$indent}{$prefix}" . ($value ? 'true' : 'false') . ',';
            } elseif (is_int($value)) {
                $lines[] = "{$indent}{$prefix}{$value},";
            } elseif (is_float($value)) {
                $formatted = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
                if (!str_contains($formatted, '.')) {
                    $formatted .= '.0';
                }
                $lines[] = "{$indent}{$prefix}{$formatted},";
            } else {
                $escaped = $this->escapeLuaString((string) $value);
                $lines[] = "{$indent}{$prefix}\"{$escaped}\",";
            }
        }

        return implode("\n", $lines) . ($lines ? "\n" : '');
    }

    private function escapeLuaString(string $str): string
    {
        return str_replace(
            ['\\', '"', "\n", "\r", "\t"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t'],
            $str
        );
    }
}
