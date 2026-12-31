<?php

declare(strict_types=1);

namespace App;

use Doctrine\DBAL\Connection;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Filter\Filter;
use Ibexa\Core\Repository\Values\User\UserReference;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'proof:run')]
final class ProofCommand extends Command
{
    private const TABLES = ['exp_language', 'exp_content_translation', 'exp_class_translation', 'exp_state_translation', 'exp_urlalias'];
    private const GSW = 1000000001;

    public function __construct(
        private readonly Repository $repository,
        #[Autowire(service: 'ibexa.persistence.connection')] private readonly Connection $db,
        #[Autowire(service: 'ibexa.cache_pool')] private readonly CacheItemPoolInterface $cache
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('step', InputArgument::REQUIRED)->addArgument('value', InputArgument::OPTIONAL, '', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $value = (string)$input->getArgument('value');
        $say = static fn (string $line) => $output->writeln('RESULT ' . $line);
        match ($input->getArgument('step')) {
            'tables' => $this->changeTables($value, $say),
            'rows' => $this->addRows(),
            'state' => $this->setState($value),
            'check' => $this->check($say),
            'explain' => $this->explain($say),
        };

        return self::SUCCESS;
    }

    /** An older site: its tables have the given collation, those of the further languages do not exist yet. */
    private function changeTables(string $collation, callable $say): void
    {
        if ($collation === 'default') {
            $collation = $this->db->fetchOne("SELECT default_collate_name FROM information_schema.character_sets WHERE character_set_name = 'utf8mb4'");
        }
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::TABLES as $table) {
            $this->db->executeStatement("DROP TABLE IF EXISTS $table");
        }
        $tables = $this->db->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
        foreach ($tables as $table) {
            $this->db->executeStatement("ALTER TABLE `$table` CONVERT TO CHARACTER SET utf8mb4 COLLATE $collation");
        }
        $removed = $this->db->executeStatement("DELETE FROM ibexa_doctrine_migration_versions WHERE version LIKE '%AddExtraLanguageTables%'");
        $say(sprintf('== %d tables in %s, record of the migration removed: %d', count($tables), $collation, $removed));
    }

    /** As Exponential writes them. */
    private function addRows(): void
    {
        $id = (int)$this->db->fetchOne('SELECT contentobject_id FROM ibexa_content_tree WHERE node_id = 2');
        $version = (int)$this->db->fetchOne('SELECT current_version FROM ibexa_content WHERE id = ?', [$id]);
        $this->db->delete('ibexa_content_name', ['content_translation' => 'gsw-CH']);
        $this->db->insert('exp_language', ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Swiss German']);
        $this->db->insert('exp_content_translation', ['contentobject_id' => $id, 'version' => $version, 'language_id' => self::GSW, 'is_edited' => 0]);
        $this->db->insert('ibexa_content_name', ['contentobject_id' => $id, 'content_version' => $version, 'content_translation' => 'gsw-CH', 'real_translation' => 'gsw-CH', 'language_id' => 0, 'name' => 'Hoi']);
    }

    private function setState(string $value): void
    {
        $this->db->delete('ibexa_site_data', ['name' => 'exp-extra-languages']);
        if ($value === 'on') {
            $this->db->insert('ibexa_site_data', ['name' => 'exp-extra-languages', 'value' => 'enabled']);
        }
        $this->cache->clear();
    }

    private function check(callable $say): void
    {
        $say('collations: ' . json_encode($this->db->fetchAllKeyValue("SELECT table_name, table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('exp_language', 'ibexa_content_name')")));
        $this->repository->getPermissionResolver()->setCurrentUserReference(new UserReference(14));
        $content = $this->repository->getContentService();
        $id = (int)$this->db->fetchOne('SELECT contentobject_id FROM ibexa_content_tree WHERE node_id = 2');
        $names = static fn ($c): string => json_encode($c->getVersionInfo()->getNames(), JSON_THROW_ON_ERROR);
        $folder = null;
        $steps = [
            'load' => fn () => $names($content->loadContent($id)),
            'load the versions' => fn () => count([...$content->loadVersions($content->loadContentInfo($id))]),
            'filter' => fn () => $names([...$content->find(new Filter(new Criterion\ContentId($id)))][0]),
            'search' => fn () => $names($this->repository->getSearchService()->findContent(new Query(['filter' => new Criterion\ContentId($id)]))->searchHits[0]->valueObject),
            'create' => function () use ($content, &$folder, $names): string {
                $struct = $content->newContentCreateStruct($this->repository->getContentTypeService()->loadContentTypeByIdentifier('folder'), 'eng-GB');
                $struct->setField('name', 'Proof');
                $draft = $content->createContent($struct, [$this->repository->getLocationService()->newLocationCreateStruct(2)]);
                $folder = $content->publishVersion($draft->getVersionInfo());

                return $names($folder);
            },
            'delete' => function () use ($content, &$folder, $id): string {
                // what was created, or an old one to see the refusal
                $content->deleteContent($folder?->getContentInfo() ?? $content->loadContentInfo($id));

                return 'deleted';
            },
        ];
        foreach ($steps as $name => $step) {
            if ($name === 'delete' && $folder === null && !$this->isOn()) {
                $say('delete: NOT RUN, nothing was created');
                continue;
            }
            $this->cache->clear();
            try {
                $say("$name: works " . $step());
            } catch (\Throwable $e) {
                $say("$name: STOPS " . substr($e->getMessage(), 0, 260));
            }
        }
    }

    private function isOn(): bool
    {
        return $this->db->fetchOne("SELECT value FROM ibexa_site_data WHERE name = 'exp-extra-languages'") === 'enabled';
    }

    /** With many rows, for ids that no content has. */
    private function explain(callable $say): void
    {
        $insert = function (string $sql, array $rows): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                $this->db->executeStatement($sql . implode(',', $chunk));
            }
        };
        $names = $translations = [];
        foreach (range(1000001, 1010000) as $id) {
            $translations[] = "($id, 1, " . self::GSW . ', 0)';
            foreach (['eng-GB', 'ger-DE', 'gsw-CH'] as $code) {
                $names[] = "($id, 1, '$code', '$code', 0, 'Name $id')";
            }
        }
        $insert('INSERT INTO ibexa_content_name (contentobject_id, content_version, content_translation, real_translation, language_id, name) VALUES ', $names);
        $insert('INSERT INTO exp_content_translation (contentobject_id, version, language_id, is_edited) VALUES ', $translations);
        $this->db->fetchAllAssociative('ANALYZE TABLE ibexa_content_name, exp_content_translation, exp_language');
        foreach (['before' => 'l.locale', 'after' => 'CONVERT(l.locale USING utf8mb4) COLLATE utf8mb4_general_ci'] as $label => $locale) {
            foreach ([1, 900] as $count) {
                $sql = 'SELECT l.locale, t.contentobject_id, t.version, t.language_id, t.is_edited, n.name FROM exp_content_translation t'
                    . ' INNER JOIN exp_language l ON l.id = t.language_id LEFT JOIN ibexa_content_name n ON n.contentobject_id = t.contentobject_id'
                    . " AND n.content_version = t.version AND n.content_translation = $locale WHERE t.contentobject_id IN ("
                    . implode(',', range(1002000, 1001999 + $count)) . ') ORDER BY t.contentobject_id ASC, t.version ASC, t.language_id ASC';
                try {
                    foreach ($this->db->fetchAllAssociative("EXPLAIN $sql") as $row) {
                        $row = array_change_key_case($row);
                        $say(sprintf('explain %s, %d ids: %s type=%s key=%s key_len=%s ref=%s rows=%s extra=%s', $label, $count, $row['table'], $row['type'], $row['key'], $row['key_len'], $row['ref'], $row['rows'], $row['extra']));
                    }
                    $start = hrtime(true);
                    for ($i = 0; $i < 20; ++$i) {
                        $rows = $this->db->fetchAllAssociative($sql);
                    }
                    $say(sprintf('explain %s, %d ids: %d rows, %d with a name, %.2f ms', $label, $count, count($rows), count(array_filter(array_column($rows, 'name'))), (hrtime(true) - $start) / 2e7));
                } catch (\Throwable $e) {
                    $say("explain $label: STOPS " . substr($e->getMessage(), 0, 200));
                    break;
                }
            }
        }
        $this->db->executeStatement('DELETE FROM ibexa_content_name WHERE contentobject_id > 1000000');
        $this->db->executeStatement('DELETE FROM exp_content_translation WHERE contentobject_id > 1000000');
    }
}
