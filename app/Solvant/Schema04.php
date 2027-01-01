<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

/** The closed vocabulary used by the pinned schema, without remote resolution. */
final class Schema04
{
    public const CONTRACT_SHA = 'e949a5dde421faea44c89c78170e16a58593702136a227865a7a867573604300';
    public const SCHEMA_SHA = '42469286bfeff50b90c7694666a80cb9d3c63f8b43c4632ff775ac57340d021b';

    public static function validate(array $wire): void
    {
        $directory = config('solvant.wire_directory');
        History::require(is_string($directory), 'Configure the approved Wire directory', 503);
        foreach (['Contract-05.md'=>self::CONTRACT_SHA,'Snapshot-04.schema.json'=>self::SCHEMA_SHA] as $file=>$sha) {
            History::require(is_readable($directory.'/'.$file) && hash_file('sha256',$directory.'/'.$file) === $sha, 'Approved shared input missing or changed: '.$file, 503);
        }
        $schema = json_decode(file_get_contents($directory.'/Snapshot-04.schema.json'), true, flags: JSON_THROW_ON_ERROR);
        // Round trip distinguishes JSON objects from arrays, including empty objects.
        $value = json_decode(json_encode($wire, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        $error = self::error($value,$schema,$schema,'$');
        History::require($error === null, 'Wire 04 export rejected: '.($error ?? ''), 422);
    }

    public static function error(mixed $v, mixed $s, array $root, string $path): ?string
    {
        if (is_bool($s)) return $s ? null : $path.': forbidden';
        if (isset($s['$ref'])) {
            $ref = $s['$ref'];
            if (!str_starts_with($ref,'#/')) return $path.': external schema reference';
            $target = $root;
            foreach (explode('/',substr($ref,2)) as $key) $target = $target[str_replace(['~1','~0'],['/','~'],$key)];
            if ($e = self::error($v,$target,$root,$path)) return $e;
        }
        if (isset($s['type'])) {
            $matches = false;
            foreach ((array)$s['type'] as $type) $matches = $matches || match ($type) {
                'object'=>$v instanceof \stdClass, 'array'=>is_array($v), 'string'=>is_string($v),
                'integer'=>is_int($v), 'number'=>is_int($v) || is_float($v), 'boolean'=>is_bool($v), 'null'=>$v === null,
                default=>false,
            };
            if (!$matches) return $path.': type';
        }
        $equal = static fn($a,$b)=>json_encode($a,JSON_THROW_ON_ERROR) === json_encode($b,JSON_THROW_ON_ERROR);
        if (array_key_exists('const',$s) && !$equal($v,$s['const'])) return $path.': constant';
        if (isset($s['enum']) && !array_filter($s['enum'],static fn($x)=>$equal($x,$v))) return $path.': enum';
        foreach (['oneOf','anyOf'] as $op) {
            if (!isset($s[$op])) continue;
            $n = 0;
            foreach ($s[$op] as $child) if (self::error($v,$child,$root,$path) === null) ++$n;
            if ($n === 0 || ($op === 'oneOf' && $n !== 1)) return $path.': '.$op;
        }
        if (isset($s['not']) && self::error($v,$s['not'],$root,$path) === null) return $path.': not';
        if (isset($s['if'])) {
            $branch = self::error($v,$s['if'],$root,$path) === null ? 'then' : 'else';
            if (isset($s[$branch]) && ($e = self::error($v,$s[$branch],$root,$path))) return $e;
        }
        if (is_int($v) || is_float($v)) {
            if (isset($s['minimum']) && $v < $s['minimum']) return $path.': minimum';
            if (isset($s['maximum']) && $v > $s['maximum']) return $path.': maximum';
        }
        if (is_string($v)) {
            $length = mb_strlen($v,'UTF-8');
            if (isset($s['minLength']) && $length < $s['minLength']) return $path.': minLength';
            if (isset($s['maxLength']) && $length > $s['maxLength']) return $path.': maxLength';
            if (isset($s['pattern']) && !preg_match('~'.str_replace('~','\\~',$s['pattern']).'~uD',$v)) return $path.': pattern';
            if (isset($s['format'])) {
                if ($s['format'] === 'date') {
                    $date = \DateTimeImmutable::createFromFormat('!Y-m-d',$v);
                    if (!$date || $date->format('Y-m-d') !== $v) return $path.': date';
                } elseif ($s['format'] === 'date-time') {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$v)) return $path.': instant';
                    try { new \DateTimeImmutable($v); $errors = \DateTimeImmutable::getLastErrors(); }
                    catch (\Exception $e) { return $path.': instant'; }
                    if ($errors && ($errors['warning_count'] || $errors['error_count'])) return $path.': instant';
                } else return $path.': unsupported format';
            }
        }
        if (is_array($v)) {
            if (isset($s['minItems']) && count($v) < $s['minItems']) return $path.': minItems';
            if (isset($s['maxItems']) && count($v) > $s['maxItems']) return $path.': maxItems';
            if ($s['uniqueItems'] ?? false) {
                $seen = [];
                foreach ($v as $item) {
                    $key = json_encode($item,JSON_THROW_ON_ERROR);
                    if (isset($seen[$key])) return $path.': duplicate item';
                    $seen[$key] = true;
                }
            }
            if (isset($s['items'])) foreach ($v as $i=>$item) if ($e = self::error($item,$s['items'],$root,$path.'.'.$i)) return $e;
        }
        if ($v instanceof \stdClass) {
            $members = (array)$v;
            if (isset($s['minProperties']) && count($members) < $s['minProperties']) return $path.': minProperties';
            foreach ($s['required'] ?? [] as $key) if (!array_key_exists($key,$members)) return $path.'.'.$key.': required';
            foreach ($s['dependentRequired'] ?? [] as $key=>$deps) {
                if (!array_key_exists($key,$members)) continue;
                foreach ($deps as $dep) if (!array_key_exists($dep,$members)) return $path.'.'.$dep.': dependentRequired';
            }
            foreach ($members as $key=>$item) {
                if (isset($s['propertyNames']) && ($e = self::error($key,$s['propertyNames'],$root,$path))) return $e;
                if (isset($s['properties'][$key])) {
                    if ($e = self::error($item,$s['properties'][$key],$root,$path.'.'.$key)) return $e;
                } elseif (array_key_exists('additionalProperties',$s)) {
                    if ($e = self::error($item,$s['additionalProperties'],$root,$path.'.'.$key)) return $e;
                }
            }
        }
        return null;
    }
}
