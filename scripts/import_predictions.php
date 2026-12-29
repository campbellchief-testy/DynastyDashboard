<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit;
umask(0077);
require dirname(__DIR__).'/app/core.php';

function importPredictions(string $source): void
{
    $legacy=realpath($source);
    if (!$legacy || !is_file($legacy)) throw new RuntimeException('Specify an existing Predictions SQLite file');
    $dir=config()['dir'];
    $path="$dir/dashboard.sqlite";
    if ($legacy===realpath($path)) throw new RuntimeException('Source is already the dashboard database');
    $pdo=db();
    $uri='file:'.str_replace('%2F','/',rawurlencode($legacy)).'?mode=ro';
    $pdo->prepare('ATTACH DATABASE ? AS legacy')->execute([$uri]);
    $tables=['prediction_cards','predictions'];
    foreach ($tables as $table) {
        if ($pdo->query("SELECT type FROM legacy.sqlite_master WHERE name='$table'")->fetchColumn()!=='table') {
            throw new RuntimeException("Missing legacy table: $table");
        }
        $expected=$pdo->query("PRAGMA main.table_info($table)")->fetchAll(PDO::FETCH_COLUMN,1);
        $actual=$pdo->query("PRAGMA legacy.table_info($table)")->fetchAll(PDO::FETCH_COLUMN,1);
        if ($actual!==$expected) throw new RuntimeException("Incompatible legacy schema: $table");
    }
    $backup="$dir/before-import-".gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite';
    $pdo->exec('VACUUM main INTO '.$pdo->quote($backup));
    echo "Private backup: $backup\n";
    $pdo->beginTransaction();
    try {
        foreach ($tables as $table) {
            if ($pdo->query("SELECT 1 FROM main.$table LIMIT 1")->fetchColumn()) {
                throw new RuntimeException('Destination contains prediction history. No merge attempted.');
            }
            $counts[$table]=$pdo->exec("INSERT INTO main.$table SELECT * FROM legacy.$table");
            if ($counts[$table] !== (int)$pdo->query("SELECT COUNT(*) FROM legacy.$table")->fetchColumn()) {
                throw new RuntimeException("Row-count mismatch in $table");
            }
        }
        if ($pdo->query('PRAGMA main.foreign_key_check')->fetch()) throw new RuntimeException('Invalid card references');
        $pdo->commit();
        echo "Imported {$counts['prediction_cards']} cards and {$counts['predictions']} picks into $path\n";
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

try {
    if ($argc!==2) throw new RuntimeException('Usage: php scripts/import_predictions.php /path/to/predictions.sqlite');
    importPredictions($argv[1]);
} catch (Throwable $error) {
    fwrite(STDERR,"Import stopped: ".$error->getMessage()."\n");
    exit(1);
}
