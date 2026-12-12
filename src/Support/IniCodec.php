<?php

namespace ZomboidConfigManager\Support;

/** Project Zomboid server .ini: flat key=value lines, # comments. Serialising keeps comments, order and unknown keys. */
final class IniCodec
{
    /** @return array<string, string> */
    public static function parse(string $raw): array
    {
        $data = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';')) {
                continue;
            }
            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eqPos));
            if ($key !== '') {
                $data[$key] = trim(substr($line, $eqPos + 1));
            }
        }

        return $data;
    }

    /**
     * Rewrites the values in $existingRaw in place and appends keys it did not have.
     * With $dropMissing, lines for keys absent from $data are removed (used after merge(), where $data holds every key to keep).
     */
    public static function serialize(array $data, string $existingRaw = '', bool $dropMissing = false): string
    {
        $written = [];
        $out = [];

        if ($existingRaw !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $existingRaw) ?: [] as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';') || ! str_contains($line, '=')) {
                    $out[] = $line;
                    continue;
                }
                $key = trim(substr($line, 0, (int) strpos($line, '=')));
                if (array_key_exists($key, $data)) {
                    $out[] = $key . '=' . self::scalar($data[$key]);
                    $written[$key] = true;
                } elseif (! $dropMissing) {
                    $out[] = $line;
                }
            }
            // The old raw text ends in a newline, which split into one empty trailing entry.
            while ($out !== [] && end($out) === '') {
                array_pop($out);
            }
        }

        foreach ($data as $key => $val) {
            if (! isset($written[$key])) {
                $out[] = $key . '=' . self::scalar($val);
            }
        }

        return implode("\n", $out) . "\n";
    }

    /**
     * Three-way merge: start from what is on disk now, and apply only the keys the user changed
     * since the page loaded ($loaded -> $edited). Keys changed on disk by something else meanwhile
     * (another tab, pz-mod-manager writing Mods=) are kept.
     *
     * @return array<string, string>
     */
    public static function merge(array $disk, array $loaded, array $edited): array
    {
        $result = $disk;
        foreach ($edited as $key => $value) {
            $value = self::scalar($value);
            if (! array_key_exists($key, $loaded) || self::scalar($loaded[$key]) !== $value) {
                $result[$key] = $value;
            }
        }
        foreach (array_diff_key($loaded, $edited) as $key => $_) {
            unset($result[$key]);
        }

        return $result;
    }

    public static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => '',
            is_array($value) => implode(';', array_map('strval', $value)),
            default => (string) $value,
        };
    }
}
