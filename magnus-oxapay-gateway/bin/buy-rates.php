<?php

/**
 * Loads a carrier rate deck (e.g. VOXBEAM_PLATINUM.csv) as a provider's buy rates in MagnusBilling
 * (Providers → Provider Rates). Run as root on the MagnusBilling server.
 *
 *   php bin/buy-rates.php FILE                      show what would change (nothing is saved)
 *   php bin/buy-rates.php FILE --apply              save it
 *
 * Options:
 *   --provider NAME|ID   the provider to load the rates for. Without it, the provider whose name or trunk matches
 *                        the file name's first word ("VOXBEAM_..." → voxbeam) is used, if there is exactly one.
 *   --create             create the provider if it does not exist (then pick it on your trunk in MagnusBilling)
 *   --remove-missing     also delete this provider's rates for prefixes that are not in the file
 *   --multiply X         convert the rates, e.g. --multiply 0.92 for a USD deck in a EUR MagnusBilling
 *   --providers          list the providers and their trunks
 *
 * Before saving, the provider's current rates are written to /root/unitycarrier-backups/buy-rates-*.csv.
 * To go back, load that file again: php bin/buy-rates.php BACKUP.csv --provider ID --remove-missing --apply
 * Existing destination names are kept; new prefixes get the deck's names.
 */

declare(strict_types=1);

use Gateway\BuyRates;
use Gateway\MagnusDb;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../app/bootstrap.php';

function out(string $text = ''): void
{
    echo $text, PHP_EOL;
}

function n($value): string
{
    return number_format((float) $value);
}

$args = array_slice($argv, 1);
$opts = ['apply' => false, 'create' => false, 'remove-missing' => false, 'providers' => false];
$provider = null;
$multiply = 1.0;
$file = null;
for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];
    if ($arg === '--provider' || $arg === '--multiply') {
        $value = $args[++$i] ?? '';
        if ($arg === '--provider') {
            $provider = $value;
        } else {
            if (!is_numeric($value) || (float) $value <= 0) {
                fwrite(STDERR, "--multiply needs a number greater than 0, e.g. 0.92\n");
                exit(1);
            }
            $multiply = (float) $value;
        }
    } elseif (isset($opts[substr($arg, 2)]) && strpos($arg, '--') === 0) {
        $opts[substr($arg, 2)] = true;
    } elseif ($arg === '-h' || $arg === '--help') {
        $file = null;
        $opts['providers'] = false;
        break;
    } elseif ($file === null && strpos($arg, '--') !== 0) {
        $file = $arg;
    } else {
        fwrite(STDERR, "Unknown option: $arg\n");
        exit(1);
    }
}

if ($file === null && !$opts['providers']) {
    out('Usage: php bin/buy-rates.php RATES.csv [--provider NAME|ID] [--apply] [--remove-missing] [--multiply X] [--create]');
    out('       php bin/buy-rates.php --providers');
    exit(1);
}

try {
    $pdo = MagnusDb::connect((string) (getenv('UC_MAGNUS_DB_CONFIG') ?: MagnusDb::DEFAULT_CONFIG));
    $rates = new BuyRates($pdo);

    if ($opts['providers']) {
        foreach ($rates->providers() as $p) {
            out('#' . $p['id'] . ' ' . $p['name'] . ' · ' . n($p['rates']) . ' buy rates · trunks: ' . ($p['trunks'] === [] ? 'none' : implode(', ', $p['trunks'])));
        }
        exit(0);
    }

    if (!is_file((string) $file)) {
        throw new RuntimeException('File not found: ' . $file);
    }
    $deck = BuyRates::parse((string) $file, $multiply);
    if ($deck['errors'] !== []) {
        out('These lines are not valid rates (nothing was saved):');
        foreach ($deck['errors'] as $error) {
            out('  ' . $error);
        }
        exit(1);
    }
    // An empty file is only useful to undo a first import (it removes everything with --remove-missing).
    if ($deck['rows'] === [] && !$opts['remove-missing']) {
        throw new RuntimeException('No rates found in ' . basename((string) $file));
    }
    $values = array_column($deck['rows'], 'rate');
    sort($values);
    out('Rate file: ' . basename((string) $file));
    out('  ' . n(count($deck['rows'])) . ' prefixes' . ($deck['currency'] !== '' ? ' · ' . $deck['currency'] : '')
        . ($multiply !== 1.0 ? ' · multiplied by ' . $multiply : '')
        . ($values !== [] ? ' · rates ' . number_format($values[0], 4) . ' to ' . number_format(end($values), 4)
            . ' (median ' . number_format($values[intdiv(count($values), 2)], 4) . ')' : '')
        . ($deck['duplicates'] > 0 ? ' · ' . n($deck['duplicates']) . ' repeated prefixes (the last one is used)' : ''));

    $base = $rates->baseCurrency();
    if ($base !== '') {
        out('MagnusBilling currency: ' . $base);
        $usd = in_array(strtoupper($base), ['USD', '$', 'US$', 'U$S'], true);
        if ($deck['currency'] === 'USD' && !$usd && $multiply === 1.0 && !in_array($base, ['0', ''], true)) {
            out('  ⚠ The deck is in USD but MagnusBilling is not. Add --multiply with the exchange rate (e.g. --multiply 0.92 for EUR).');
        }
    }

    // Which provider.
    $chosen = null;
    if ($provider !== null && $provider !== '') {
        $chosen = $rates->findProvider($provider);
        if ($chosen === null && $opts['create'] && $opts['apply'] && !ctype_digit($provider)) {
            $chosen = $rates->createProvider($provider);
            out('Created provider "' . $chosen['name'] . '". In MagnusBilling, set it as the Provider of your ' . $provider . ' trunk.');
        }
    } elseif (preg_match('/^[a-z]+/i', basename((string) $file), $m)) {
        $chosen = $rates->guessProvider($m[0]);
    }
    if ($chosen === null) {
        out();
        out($provider !== null
            ? 'There is no provider "' . $provider . '"' . ($opts['create'] ? '' : ' (add --create --apply to create it)') . '. Providers:'
            : 'Which provider are these buy rates for? Add --provider NAME or --provider ID. Providers:');
        foreach ($rates->providers() as $p) {
            out('  #' . $p['id'] . ' ' . $p['name'] . ' · ' . n($p['rates']) . ' buy rates · trunks: ' . ($p['trunks'] === [] ? 'none' : implode(', ', $p['trunks'])));
        }
        exit(1);
    }
    out('Provider: #' . $chosen['id'] . ' ' . $chosen['name'] . ' · trunks: ' . ($chosen['trunks'] === [] ? 'none yet (set this provider on your trunk)' : implode(', ', $chosen['trunks'])));

    $plan = $rates->plan($chosen['id'], $deck['rows']);
    out();
    out('Changes:');
    out('  new destinations added to MagnusBilling: ' . n($plan['new_prefixes']));
    out('  new buy rates:                           ' . n($plan['new_rates']));
    out('  changed buy rates:                       ' . n($plan['changed']) . ' (' . n($plan['cheaper']) . ' cheaper, ' . n($plan['dearer']) . ' dearer)');
    out('  unchanged:                               ' . n($plan['unchanged']));
    if ($plan['missing'] > 0) {
        out('  rates of this provider not in the file:  ' . n($plan['missing'])
            . ($opts['remove-missing'] ? ' → deleted' : ' → kept (add --remove-missing to delete them)'));
    }
    if ($plan['increases'] !== []) {
        out('Biggest increases:');
        foreach ($plan['increases'] as $up) {
            out('  ' . $up['prefix'] . ' ' . $up['destination'] . ': ' . number_format($up['old'], 4) . ' → ' . number_format($up['new'], 4));
        }
    }

    if (!$opts['apply']) {
        out();
        out('Nothing was saved. Run the same command with --apply to save it.');
        exit(0);
    }

    $dir = getenv('UC_BACKUP_ROOT') ?: '/root/unitycarrier-backups';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create ' . $dir);
    }
    $backup = $dir . '/buy-rates-provider' . $chosen['id'] . '-' . date('Ymd-His') . '.csv';
    $saved = $rates->export($chosen['id'], $backup);
    @chmod($backup, 0600);
    out();
    out('Backup of the current ' . n($saved) . ' buy rates: ' . $backup);

    $started = microtime(true);
    $result = $rates->apply($chosen['id'], $deck['rows'], $opts['remove-missing']);
    out('✅ Saved in ' . number_format(microtime(true) - $started, 1) . ' s: ' . n($result['inserted']) . ' added, ' . n($result['updated']) . ' updated, '
        . n($result['unchanged']) . ' unchanged' . ($result['removed'] > 0 ? ', ' . n($result['removed']) . ' removed' : '')
        . ($result['prefixes_added'] > 0 ? ' · ' . n($result['prefixes_added']) . ' new destinations' : '') . '.');
    out('To undo: php ' . $argv[0] . ' ' . $backup . ' --provider ' . $chosen['id'] . ' --remove-missing --apply');
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
