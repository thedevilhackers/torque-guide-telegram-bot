<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Imports a carrier's rate deck as a provider's buy rates in MagnusBilling (Providers → Provider Rates,
 * table pkg_rate_provider), the way MagnusBilling's own "Import CSV" does, but without MariaDB's local_infile and
 * without renaming existing destinations:
 *
 * - prefixes that MagnusBilling does not know yet are added to pkg_prefix with the deck's destination name;
 * - the provider's rate for each prefix is added, or updated when it changed;
 * - with $removeMissing, the provider's rates for prefixes no longer in the deck are deleted.
 *
 * At call end MagnusBilling uses the longest matching prefix of the trunk's provider: the first block
 * (buyrateinitblock, seconds) is always charged, then the call is rounded up to the increment (buyrateincrement).
 */
final class BuyRates
{
    /** Header names (lower case) for each field. Files without a header use MagnusBilling's order. */
    private const HEADERS = [
        'prefix' => ['prefix', 'code', 'dial code', 'dialcode', 'dialprefix'],
        'destination' => ['named route name', 'destination', 'route name', 'description', 'name'],
        'rate' => ['new rate', 'rate', 'buyrate', 'buy rate', 'price'],
        'init' => ['connection unit', 'buyrateinitblock', 'initblock', 'initial increment', 'first increment', 'min duration'],
        'increment' => ['bill unit', 'buyrateincrement', 'billingblock', 'increment', 'next increment'],
        'minimum' => ['minimal_time_buy', 'minimal time'],
        'currency' => ['currency'],
    ];

    /** @var \PDO */
    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Reads a rate deck: a carrier file with a header (Voxbeam and similar), or MagnusBilling's import order
     * prefix,destination,buyrate,buyrateinitblock,buyrateincrement[,minimal_time_buy]. A repeated prefix: the last one wins.
     *
     * @param float $multiply converts the rates, e.g. 0.92 for USD to EUR
     * @return array{rows: array<string,array{prefix:string,destination:string,rate:float,init:int,increment:int,minimum:int}>,
     *               currency:string, duplicates:int, errors:list<string>}
     */
    public static function parse(string $file, float $multiply = 1.0): array
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open ' . $file);
        }
        $first = fgets($handle);
        if ($first === false) {
            throw new \RuntimeException('The file is empty.');
        }
        $first = (string) preg_replace('/^\xEF\xBB\xBF/', '', $first);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $head = array_map(static function ($v): string {
            return strtolower(trim((string) $v));
        }, str_getcsv(rtrim($first, "\r\n"), $delimiter));

        $columns = ['prefix' => 0, 'destination' => 1, 'rate' => 2, 'init' => 3, 'increment' => 4, 'minimum' => 5];
        $hasHeader = !preg_match('/^\d{1,18}$/', $head[0] ?? '');
        if ($hasHeader) {
            $columns = [];
            foreach (self::HEADERS as $field => $names) {
                foreach ($names as $name) {
                    $index = array_search($name, $head, true);
                    if ($index !== false) {
                        $columns[$field] = (int) $index;
                        break;
                    }
                }
            }
            foreach (['prefix', 'rate'] as $required) {
                if (!isset($columns[$required])) {
                    throw new \RuntimeException('No "' . $required . '" column in the header: ' . implode(', ', $head));
                }
            }
        } else {
            rewind($handle);
        }

        $rows = [];
        $errors = [];
        $currencies = [];
        $count = 0;
        $line = $hasHeader ? 1 : 0;
        while (($fields = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;
            if ($fields === [null] || trim(implode('', $fields)) === '') {
                continue;
            }
            $get = static function (string $field) use ($columns, $fields): string {
                return isset($columns[$field]) ? trim((string) ($fields[$columns[$field]] ?? '')) : '';
            };
            $prefix = $get('prefix');
            $rate = str_replace(',', '.', $get('rate'));
            $init = $get('init') === '' ? '1' : $get('init');
            $increment = $get('increment') === '' ? '1' : $get('increment');
            $minimum = $get('minimum') === '' ? '0' : $get('minimum');
            if (!preg_match('/^\d{1,18}$/', $prefix) || !preg_match('/^\d{1,9}(\.\d{1,8})?$/', $rate)
                || !ctype_digit($init) || !ctype_digit($increment) || !ctype_digit($minimum)) {
                if (count($errors) < 20) {
                    $errors[] = 'line ' . $line . ': ' . implode(',', array_map('strval', $fields));
                } elseif (count($errors) === 20) {
                    $errors[] = '…';
                }
                continue;
            }
            if (($c = strtoupper($get('currency'))) !== '') {
                $currencies[$c] = true;
            }
            $count++;
            $destination = (string) preg_replace('/\s+/', ' ', $get('destination'));
            $rows[$prefix] = [
                'prefix' => $prefix,
                'destination' => function_exists('mb_substr') ? mb_substr($destination, 0, 60, 'UTF-8') : substr($destination, 0, 60),
                'rate' => round((float) $rate * $multiply, 6),
                'init' => max(1, (int) $init),
                'increment' => max(1, (int) $increment),
                'minimum' => (int) $minimum,
            ];
        }
        fclose($handle);

        return ['rows' => $rows, 'currency' => implode('/', array_keys($currencies)), 'duplicates' => $count - count($rows), 'errors' => $errors];
    }

    // ------------------------------------------------------------------ providers

    /**
     * @return list<array{id:int, name:string, rates:int, trunks:list<string>}>
     */
    public function providers(): array
    {
        $trunks = [];
        try {
            foreach ($this->pdo->query('SELECT id_provider, trunkcode, host FROM pkg_trunk ORDER BY id')->fetchAll() as $t) {
                $trunks[(int) $t['id_provider']][] = trim((string) $t['trunkcode']) . ' → ' . trim((string) $t['host']);
            }
        } catch (\Throwable $e) {
        }
        $out = [];
        $rows = $this->pdo->query('SELECT p.id, p.provider_name, (SELECT COUNT(*) FROM pkg_rate_provider r WHERE r.id_provider = p.id) AS rates
            FROM pkg_provider p ORDER BY p.id')->fetchAll();
        foreach ($rows as $p) {
            $out[] = ['id' => (int) $p['id'], 'name' => trim((string) $p['provider_name']), 'rates' => (int) $p['rates'], 'trunks' => $trunks[(int) $p['id']] ?? []];
        }

        return $out;
    }

    /** A provider by ID or exact name (any case). */
    public function findProvider(string $nameOrId): ?array
    {
        foreach ($this->providers() as $provider) {
            if ((ctype_digit($nameOrId) && $provider['id'] === (int) $nameOrId) || strcasecmp($provider['name'], trim($nameOrId)) === 0) {
                return $provider;
            }
        }

        return null;
    }

    /** The only provider whose name or trunks contain $word (e.g. "voxbeam"), or null. */
    public function guessProvider(string $word): ?array
    {
        $word = strtolower($word);
        if (strlen($word) < 3) {
            return null;
        }
        $found = array_values(array_filter($this->providers(), static function (array $p) use ($word): bool {
            return strpos(strtolower($p['name'] . ' ' . implode(' ', $p['trunks'])), $word) !== false;
        }));

        return count($found) === 1 ? $found[0] : null;
    }

    public function createProvider(string $name): array
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 30) {
            throw new \RuntimeException('Provider names are 1 to 30 characters.');
        }
        $this->pdo->prepare('INSERT INTO pkg_provider (provider_name, description) VALUES (?, ?)')
            ->execute([$name, 'Created by the buy-rates import']);

        return (array) $this->findProvider($name);
    }

    /** MagnusBilling's System Currency setting, or ''. */
    public function baseCurrency(): string
    {
        try {
            $stmt = $this->pdo->prepare("SELECT config_value FROM pkg_configuration WHERE config_key = 'base_currency'");
            $stmt->execute();

            return trim((string) $stmt->fetchColumn());
        } catch (\Throwable $e) {
            return '';
        }
    }

    // ------------------------------------------------------------------ plan and apply

    /**
     * What an import would change.
     *
     * @param array<string,array> $rows from parse()
     * @return array{new_prefixes:int, new_rates:int, changed:int, cheaper:int, dearer:int, unchanged:int, missing:int,
     *               increases:list<array{prefix:string,destination:string,old:float,new:float}>}
     */
    public function plan(int $providerId, array $rows): array
    {
        [$prefixes, $existing] = $this->load($providerId);
        $plan = ['new_prefixes' => 0, 'new_rates' => 0, 'changed' => 0, 'cheaper' => 0, 'dearer' => 0, 'unchanged' => 0, 'missing' => 0, 'increases' => []];
        $seen = [];
        foreach ($rows as $prefix => $row) {
            $prefix = (string) $prefix;
            if (!isset($prefixes[$prefix])) {
                $plan['new_prefixes']++;
                $plan['new_rates']++;
                continue;
            }
            $idPrefix = $prefixes[$prefix]['id'];
            $seen[$idPrefix] = true;
            if (!isset($existing[$idPrefix])) {
                $plan['new_rates']++;
                continue;
            }
            $old = $existing[$idPrefix][0];
            if (!self::differs($old, $row)) {
                $plan['unchanged']++;
                continue;
            }
            $plan['changed']++;
            if ($row['rate'] < (float) $old['buyrate']) {
                $plan['cheaper']++;
            } elseif ($row['rate'] > (float) $old['buyrate']) {
                $plan['dearer']++;
                $plan['increases'][] = ['prefix' => $prefix, 'destination' => $prefixes[$prefix]['destination'], 'old' => (float) $old['buyrate'], 'new' => $row['rate']];
            }
        }
        $plan['missing'] = count(array_diff_key($existing, $seen));
        usort($plan['increases'], static function (array $a, array $b): int {
            return ($b['new'] - $b['old']) <=> ($a['new'] - $a['old']);
        });
        $plan['increases'] = array_slice($plan['increases'], 0, 5);

        return $plan;
    }

    /**
     * Saves the deck as the provider's buy rates, in one transaction.
     *
     * @return array{prefixes_added:int, inserted:int, updated:int, unchanged:int, removed:int}
     */
    public function apply(int $providerId, array $rows, bool $removeMissing = false): array
    {
        $lock = 'mbilling-rate-provider-import-' . $providerId; // the same lock as MagnusBilling's own import
        $locked = false;
        try {
            $locked = (int) $this->pdo->query('SELECT GET_LOCK(' . $this->pdo->quote($lock) . ', 30)')->fetchColumn() === 1;
            if (!$locked) {
                throw new \RuntimeException('Another rate import is running for this provider. Try again in a minute.');
            }
        } catch (\PDOException $e) {
            // No GET_LOCK (not MariaDB/MySQL): carry on.
        }

        $result = ['prefixes_added' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0];
        $this->pdo->beginTransaction();
        try {
            [$prefixes, $existing] = $this->load($providerId);
            $addPrefix = $this->pdo->prepare('INSERT INTO pkg_prefix (prefix, destination) VALUES (?, ?)');
            $insert = $this->pdo->prepare('INSERT INTO pkg_rate_provider (id_provider, id_prefix, buyrate, buyrateinitblock, buyrateincrement, minimal_time_buy)
                VALUES (?, ?, ?, ?, ?, ?)');
            $update = $this->pdo->prepare('UPDATE pkg_rate_provider SET buyrate = ?, buyrateinitblock = ?, buyrateincrement = ?, minimal_time_buy = ? WHERE id = ?');
            $seen = [];
            foreach ($rows as $prefix => $row) {
                $prefix = (string) $prefix;
                if (!isset($prefixes[$prefix])) {
                    $addPrefix->execute([$prefix, $row['destination'] !== '' ? $row['destination'] : $prefix]);
                    $prefixes[$prefix] = ['id' => (int) $this->pdo->lastInsertId(), 'destination' => $row['destination']];
                    $result['prefixes_added']++;
                }
                $idPrefix = $prefixes[$prefix]['id'];
                $seen[$idPrefix] = true;
                $rate = number_format($row['rate'], 6, '.', '');
                if (!isset($existing[$idPrefix])) {
                    $insert->execute([$providerId, $idPrefix, $rate, $row['init'], $row['increment'], $row['minimum']]);
                    $result['inserted']++;
                    continue;
                }
                if (!self::differs($existing[$idPrefix][0], $row)) {
                    $result['unchanged']++;
                    continue;
                }
                foreach ($existing[$idPrefix] as $old) { // a prefix listed twice for the provider: keep both in step
                    $update->execute([$rate, $row['init'], $row['increment'], $row['minimum'], (int) $old['id']]);
                }
                $result['updated']++;
            }
            if ($removeMissing) {
                $ids = [];
                foreach (array_diff_key($existing, $seen) as $olds) {
                    foreach ($olds as $old) {
                        $ids[] = (int) $old['id'];
                    }
                }
                foreach (array_chunk($ids, 500) as $chunk) {
                    $this->pdo->exec('DELETE FROM pkg_rate_provider WHERE id IN (' . implode(',', $chunk) . ')');
                }
                $result['removed'] = count(array_diff_key($existing, $seen));
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        } finally {
            if ($locked) {
                $this->pdo->query('SELECT RELEASE_LOCK(' . $this->pdo->quote($lock) . ')');
            }
        }

        return $result;
    }

    /**
     * Writes the provider's current buy rates in MagnusBilling's import format (a backup; import it again to restore).
     *
     * @return int number of rates written
     */
    public function export(int $providerId, string $file): int
    {
        $out = fopen($file, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Cannot write ' . $file);
        }
        fputcsv($out, ['prefix', 'destination', 'buyrate', 'buyrateinitblock', 'buyrateincrement', 'minimal_time_buy']);
        $stmt = $this->pdo->prepare('SELECT p.prefix, p.destination, r.buyrate, r.buyrateinitblock, r.buyrateincrement, r.minimal_time_buy
            FROM pkg_rate_provider r JOIN pkg_prefix p ON p.id = r.id_prefix WHERE r.id_provider = ? ORDER BY p.prefix');
        $stmt->execute([$providerId]);
        $n = 0;
        foreach ($stmt as $row) {
            fputcsv($out, [$row['prefix'], $row['destination'], $row['buyrate'], $row['buyrateinitblock'], $row['buyrateincrement'], $row['minimal_time_buy']]);
            $n++;
        }
        fclose($out);

        return $n;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @return array{0: array<string,array{id:int,destination:string}>, 1: array<int,list<array<string,mixed>>>}
     *         prefixes by prefix, and the provider's rates by id_prefix
     */
    private function load(int $providerId): array
    {
        $prefixes = [];
        foreach ($this->pdo->query('SELECT id, prefix, destination FROM pkg_prefix') as $row) {
            $prefixes[(string) $row['prefix']] = ['id' => (int) $row['id'], 'destination' => (string) $row['destination']];
        }
        $existing = [];
        $stmt = $this->pdo->prepare('SELECT id, id_prefix, buyrate, buyrateinitblock, buyrateincrement, minimal_time_buy
            FROM pkg_rate_provider WHERE id_provider = ? ORDER BY id');
        $stmt->execute([$providerId]);
        foreach ($stmt as $row) {
            $existing[(int) $row['id_prefix']][] = $row;
        }

        return [$prefixes, $existing];
    }

    private static function differs(array $old, array $row): bool
    {
        return abs((float) $old['buyrate'] - $row['rate']) > 0.0000005
            || (int) $old['buyrateinitblock'] !== $row['init']
            || (int) $old['buyrateincrement'] !== $row['increment']
            || (int) $old['minimal_time_buy'] !== $row['minimum'];
    }
}
