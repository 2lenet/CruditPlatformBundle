<?php

declare(strict_types=1);

namespace Lle\CruditPlatformBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CruditBundle\Brick\TemplateBrick\TemplateConfig;
use Lle\CruditBundle\Contracts\DatasourceInterface;
use Lle\CruditBundle\Crud\AbstractCrudConfig;
use Lle\CruditBundle\Dto\Action\DropdownAction;
use Lle\CruditBundle\Dto\Action\ItemAction;
use Lle\CruditBundle\Dto\Action\ListAction;
use Lle\CruditBundle\Dto\Path;
use Lle\CruditPlatformBundle\Service\CruditCredentialWarmup;
use PHPUnit\Framework\TestCase;

/**
 * The warmup creates the roles that Crudit generates for the actions and the tabs without setRole().
 */
class CruditCredentialWarmupTest extends TestCase
{
    /** @return array<string, string> role => type */
    private function warmUp(AbstractCrudConfig $config): array
    {
        $warmup = new class (
            [$config],
            $this->createStub(CredentialRepository::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CredentialFactory::class),
        ) extends CruditCredentialWarmup {
            /** @var array<string, string> */
            public array $created = [];

            protected function checkAndCreateCredential(
                string $role,
                ?string $section,
                ?string $label,
                ?array $statusList = null,
                ?bool $visible = true,
                ?string $type = null,
            ): void {
                $this->created[$role] = (string)$type;
            }
        };
        $warmup->warmUp();

        return $warmup->created;
    }

    private function createConfig(): AbstractCrudConfig
    {
        $datasource = $this->createStub(DatasourceInterface::class);
        $datasource->method('getClassName')->willReturn('App\\Entity\\Book');

        return new class ($datasource) extends AbstractCrudConfig {
            public function __construct(DatasourceInterface $datasource)
            {
                $this->datasource = $datasource;
            }

            public function getName(): string
            {
                return 'BOOK';
            }

            public function getRootRoute(): string
            {
                return 'app_crudit_book';
            }

            public function getFields(string $key): array
            {
                return [];
            }

            public function getListActions(): array
            {
                return [
                    ListAction::new('action.book.print', Path::new('app_crudit_book_print'))->setIsBatch(),
                    ListAction::new('action.book.import', Path::new('app_crudit_book_import')),
                ];
            }

            public function getItemActions(): array
            {
                return [
                    ItemAction::new('action.book.copy', Path::new('app_crudit_book_copy')),
                    ItemAction::new('action.book.archive', Path::new('app_crudit_book_archive'))
                        ->setRole('ROLE_CUSTOM_ARCHIVE'),
                    DropdownAction::new('action.book.more', [
                        [ItemAction::new('action.book.export_xml', Path::new('app_crudit_book_export_xml'))],
                    ]),
                ];
            }

            public function getShowActions(): array
            {
                return [ItemAction::new('action.list', Path::new('app_crudit_book_index'))];
            }

            public function getTabs(): array
            {
                return ['tab.delivery_billing' => [TemplateConfig::new()]];
            }
        };
    }

    public function testTheDefaultRolesOfTheActionsAreCreated(): void
    {
        $roles = $this->warmUp($this->createConfig());

        self::assertSame('credential.action_batch.list', $roles['ROLE_BOOK_ACTIONBATCH_PRINT']);
        self::assertSame('credential.action.list', $roles['ROLE_BOOK_ACTION_IMPORT']);
        self::assertSame('credential.action.item', $roles['ROLE_BOOK_ACTION_COPY']);
        self::assertSame('credential.action.item', $roles['ROLE_CUSTOM_ARCHIVE']);
        self::assertArrayNotHasKey('ROLE_BOOK_ACTION_ARCHIVE', $roles);
        self::assertSame('credential.action.show', $roles['ROLE_BOOK_INDEX']);
    }

    public function testTheActionsOfADropdownAreCreated(): void
    {
        $roles = $this->warmUp($this->createConfig());

        self::assertSame('credential.action.item', $roles['ROLE_BOOK_ACTION_EXPORTXML']);
    }

    public function testTheDefaultRolesOfTheTabsAndTheirBricksAreCreated(): void
    {
        $roles = $this->warmUp($this->createConfig());

        self::assertArrayHasKey('ROLE_BOOK_TAB_DELIVERYBILLING', $roles);
        self::assertArrayHasKey('ROLE_BOOK_TEMPLATE_DELIVERYBILLING', $roles);
    }
}
