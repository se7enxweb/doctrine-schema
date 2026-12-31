<?php

declare(strict_types=1);

namespace App;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Event\ConsoleCommandEvent;

/**
 * Prototype. Hides the tables of the platform from the commands of Doctrine that compare the whole database with the
 * entities. Every other command, the installer and the commands of the platform see all tables.
 */
final class PlatformTablesFilter
{
    private const COMMANDS = ['doctrine:migrations:diff', 'doctrine:schema:update', 'doctrine:schema:validate'];

    /** Core's own listener asks this: it must not add the hidden tables to the target */
    public static bool $active = false;

    private Closure $schemaBuilder;

    private Closure $doctrine;

    /** @var array<string, int>|null */
    private ?array $hidden = null;

    public function __construct(Closure $schemaBuilder, Closure $doctrine)
    {
        $this->schemaBuilder = $schemaBuilder;
        $this->doctrine = $doctrine;
    }

    /**
     * @param mixed $asset
     */
    public function __invoke($asset): bool
    {
        if ($this->hidden === null) {
            return true;
        }
        $name = is_string($asset) ? $asset : $asset->getName();

        return !isset($this->hidden[strtolower(trim($name, '"`[]'))]);
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        if ($command === null || !in_array($command->getName(), self::COMMANDS, true)) {
            return;
        }

        $names = ['ibexa_doctrine_migration_versions'];
        foreach (($this->schemaBuilder)()->buildSchema()->getTables() as $table) {
            $names[] = strtolower($table->getName());
        }
        // a table that an entity describes stays visible
        $manager = ($this->doctrine)()->getManager($event->getInput()->getOption('em'));
        if ($manager instanceof EntityManagerInterface) {
            foreach ($manager->getMetadataFactory()->getAllMetadata() as $metadata) {
                $names = array_diff($names, [strtolower($metadata->getTableName())]);
            }
        }
        $this->hidden = array_flip($names);
        self::$active = true;
    }
}
