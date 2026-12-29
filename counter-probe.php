<?php

declare(strict_types=1);

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\DatabaseCapabilitiesResolver;
use Ibexa\DoctrineSchema\Database\DbPlatform\OracleDbPlatform;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;

require __DIR__ . '/vendor/autoload.php';

$configuration = new Configuration();
$platform = new OracleDbPlatform();
$platform->configure($configuration);
$connection = DriverManager::getConnection((new DsnParser(['oci8' => 'oci8']))->parse((string)getenv('ORACLE_DATABASE_URL')), $configuration);
$native = $connection->getNativeConnection();
$show = static function (string $step) use ($native): void {
    $s = oci_parse($native, "SELECT C.COLUMN_NAME, C.IDENTITY_OPTIONS, S.LAST_NUMBER, S.CACHE_SIZE FROM USER_TAB_IDENTITY_COLS C JOIN USER_SEQUENCES S ON S.SEQUENCE_NAME = C.SEQUENCE_NAME WHERE C.TABLE_NAME = 'DS_FIELD'");
    oci_execute($s, OCI_NO_AUTO_COMMIT);
    echo 'PROBE ', $step, ': ', json_encode(oci_fetch_assoc($s)), "\n";
};
$schema = (new SchemaImporter())->importFromSource(<<<'YAML'
    tables:
        ds_field:
            id:
                id: { type: integer, nullable: false, options: { autoincrement: true } }
                version: { type: integer, nullable: false, options: { default: '0' } }
            fields:
                name: { type: string, nullable: true, length: 20 }
    YAML);
foreach ([false, true] as $isInTransaction) {
    echo 'PROBE === ', $isInTransaction ? 'in a transaction' : 'without a transaction', "\n";
    foreach ($schema->toSql($platform) as $sql) {
        $connection->executeStatement($sql);
    }
    $show('created');
    foreach ([1, 2] as $import) {
        if ($isInTransaction) {
            $connection->beginTransaction();
        }
        $connection->executeStatement('DELETE FROM ds_field');
        for ($id = 130; $id <= 220; ++$id) {
            $connection->insert('ds_field', ['id' => $id, 'version' => 1, 'name' => 'x']);
        }
        $show('import ' . $import);
        DatabaseCapabilitiesResolver::resolve($platform)->resetIdCounters($connection);
        $show('reset ' . $import);
        if ($isInTransaction) {
            $connection->commit();
        }
    }
    try {
        $connection->insert('ds_field', ['version' => 1, 'name' => 'next']);
        echo 'PROBE next id: ', $connection->lastInsertId(), "\n";
    } catch (Throwable $e) {
        echo 'PROBE ', strtok($e->getMessage(), "\n"), "\n";
    }
    $connection->executeStatement('DROP TABLE ds_field PURGE');
}
