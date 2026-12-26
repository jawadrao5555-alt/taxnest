<?php

namespace App\Services;

use App\Models\HrOrganization;
use DateTimeImmutable;

/** One enrolled ledger per HR workspace. Rotation or revocation does not rewrite its evidence. */
final class HrDastakProfile
{
    public static function id(mixed $id): bool
    {
        return is_int($id) && $id > 0 && $id <= 9007199254740991;
    }

    public static function day(mixed $value): bool
    {
        return is_string($value) && preg_match('/^20\d\d-\d\d-\d\d$/D', $value)
            && DateTimeImmutable::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value;
    }

    public static function fields(array $data, array $keys): bool
    {
        return count($data) === count($keys) && !array_diff($keys, array_keys($data));
    }

    public function get(int $organization): ?array
    {
        $p = config('dastak.profiles.'.$organization);
        if (!is_array($p) || !self::id($organization) || ($p['organization_id'] ?? null) !== $organization
            || !array_key_exists('linked_company_id', $p)
            || ($p['linked_company_id'] !== null && !self::id($p['linked_company_id']))
            || !self::day($p['from'] ?? null) || !self::day($p['until'] ?? null) || $p['from'] > $p['until']
            || !is_array($p['bindings'] ?? null) || !array_is_list($p['bindings'])
            || !$p['bindings'] || count($p['bindings']) > 10000) {
            return null;
        }
        foreach (['site', 'source_id'] as $k) {
            if (!is_string($p[$k] ?? null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,49}$/D', $p[$k])) {
                return null;
            }
        }

        foreach (['automation', 'approvals', 'payroll'] as $key) {
            if (array_key_exists($key, $p) && !is_bool($p[$key])) {
                return null;
            }
        }
        if ((($p['automation'] ?? false) || ($p['payroll'] ?? false)) && !self::id($p['actor_id'] ?? null)) {
            return null;
        }
        if (array_key_exists('automation_from', $p) && (!self::day($p['automation_from'])
            || $p['automation_from'] < $p['from'] || $p['automation_from'] > $p['until'])) {
            return null;
        }

        $seen = [];
        foreach ($p['bindings'] as $b) {
            if (!is_array($b) || !self::fields($b, ['person', 'employee_id', 'code', 'number'])
                || !self::id($b['person']) || !self::id($b['employee_id'])) {
                return null;
            }
            foreach (['code' => 22, 'number' => 64] as $k => $limit) {
                $v = $b[$k];
                if (!is_string($v) || trim($v) !== $v || $v === '' || mb_strlen($v) > $limit
                    || preg_match('/\p{C}/u', $v)) {
                    return null;
                }
            }
            foreach ($b as $k => $value) {
                $key = mb_strtolower((string) $value);
                if (isset($seen[$k][$key])) {
                    return null;
                }
                $seen[$k][$key] = true;
            }
        }
        return $p;
    }

    /** Digest the exact roster and date window shared with the office, independent of array order. */
    public static function mappingHash(array $profile): string
    {
        $rows = [];
        foreach ($profile['bindings'] as $b) {
            $rows[$b['person']] = [$b['person'], $b['code'], $b['employee_id'], $b['number']];
        }
        ksort($rows, SORT_NUMERIC);
        $bytes = json_encode([$profile['from'], $profile['until'], array_values($rows)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);

        return hash('sha256', $bytes);
    }

    public function authenticates(?array $profile, string $header, bool $salary = false): bool
    {
        $key = $salary ? 'salary_token_sha256' : 'token_sha256';
        if (!$profile || !preg_match('/\ABearer ([a-f0-9]{64})\z/', $header, $matches)
            || !is_string($profile[$key] ?? null)) {
            return false;
        }
        $hash = hash('sha256', $matches[1]);
        if (!hash_equals($profile[$key], $hash)) {
            return false;
        }
        foreach (config('dastak.profiles', []) as $id => $other) {
            foreach (['token_sha256', 'salary_token_sha256'] as $otherKey) {
                if (($id !== $profile['organization_id'] || $otherKey !== $key)
                    && ($other[$otherKey] ?? null) === $hash) {
                    return false;
                }
            }
        }
        return true;
    }

    public function matches(HrOrganization $office, array $profile): bool
    {
        $company = $office->linked_company_id === null ? null : (int) $office->linked_company_id;
        return (int) $office->id === $profile['organization_id'] && $office->status === 'active'
            && $office->timezone === 'Asia/Karachi' && $company === $profile['linked_company_id']
            && ($company === null || $office->linkedCompany()->first()?->isActive());
    }
}
