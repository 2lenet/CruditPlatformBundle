<?php

declare(strict_types=1);

namespace Lle\CruditPlatformBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CruditBundle\Brick\LinksBrick\LinksConfig;
use Lle\CruditBundle\Brick\SublistBrick\SublistConfig;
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
    /** @var array<string, string> role => rubrique of the last credential created */
    private array $rubriques = [];

    /** @return array<string, string> role => type */
    private function warmUp(AbstractCrudConfig $config, ?AbstractCrudConfig $other = null): array
    {
        $warmup = new class (
            array_filter([$config, $other]),
            $this->createStub(CredentialRepository::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CredentialFactory::class),
        ) extends CruditCredentialWarmup {
            /** @var array<string, string> */
            public array $created = [];

            /** @var array<string, string> */
            public array $rubriques = [];

            protected function checkAndCreateCredential(
                string $role,
                ?string $section,
                ?string $label,
                ?array $statusList = null,
                ?bool $visible = true,
                ?string $type = null,
            ): void {
                $this->created[$role] = (string)$type;
                $this->rubriques[$role] = (string)$section;
            }
        };
        $warmup->warmUp();
        $this->rubriques = $warmup->rubriques;

        return $warmup->created;
    }

    private function createConfig(string $name = 'BOOK', ?AbstractCrudConfig $other = null): AbstractCrudConfig
    {
        $datasource = $this->createStub(DatasourceInterface::class);
        $datasource->method('getClassName')->willReturn('App\\Entity\\Book');

        return new class ($datasource, $name, $other) extends AbstractCrudConfig {
            public function __construct(
                DatasourceInterface $datasource,
                private readonly string $name,
                private readonly ?AbstractCrudConfig $other,
            ) {
                $this->datasource = $datasource;
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getRootRoute(): string
            {
                return 'app_crudit_' . strtolower($this->name);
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
                    DropdownAction::new('action.book.tools', [])->setRole('ROLE_BOOK_TOOLS'),
                    ItemAction::new('action.book.see_author', Path::new('app_crudit_author_show')),
                ];
            }

            public function getShowActions(): array
            {
                return [ItemAction::new('action.list', Path::new('app_crudit_book_index'))];
            }

            public function getTabs(): array
            {
                $tabs = ['tab.delivery_billing' => [TemplateConfig::new()]];
                if ($this->other) {
                    $tabs['tab.authors'] = [
                        SublistConfig::new('authors', $this->other)
                            ->addAction(ItemAction::new('action.author.unlink', Path::new('app_crudit_author_unlink'))),
                        LinksConfig::new()
                            ->addAction(ListAction::new('action.book.links', Path::new('app_crudit_book_links'))),
                    ];
                }

                return $tabs;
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
        // the role of the route belongs to the crud (createRoleForAction()): "back to the list" does not overwrite it
        self::assertSame('credential.action', $roles['ROLE_BOOK_INDEX']);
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

    public function testTheCredentialOfADropdownWithARoleIsCreated(): void
    {
        $roles = $this->warmUp($this->createConfig());

        self::assertArrayHasKey('ROLE_BOOK_TOOLS', $roles);
    }

    public function testTheRoleOfTheRouteOfACrudIsNotCreatedByAnAction(): void
    {
        $roles = $this->warmUp($this->createConfig('BOOK', $this->createConfig('AUTHOR')), $this->createConfig('AUTHOR'));

        // "back to the list" and "see the author": the credentials of the routes belong to their crud
        self::assertSame('BOOK', $this->rubriques['ROLE_BOOK_INDEX']);
        self::assertSame('credential.action', $roles['ROLE_BOOK_INDEX']);
        self::assertSame('credential.action', $roles['ROLE_AUTHOR_SHOW']);
        self::assertSame('AUTHOR', $this->rubriques['ROLE_AUTHOR_SHOW']);
    }

    public function testTheActionsOfTheBricksOfATabAreCreated(): void
    {
        $author = $this->createConfig('AUTHOR');
        $roles = $this->warmUp($this->createConfig('BOOK', $author), $author);

        self::assertSame('credential.action.item', $roles['ROLE_AUTHOR_ACTION_UNLINK']);
        self::assertSame('AUTHOR', $this->rubriques['ROLE_AUTHOR_ACTION_UNLINK']);
        self::assertSame('credential.action.item', $roles['ROLE_BOOK_ACTION_LINKS']);
        self::assertSame('BOOK', $this->rubriques['ROLE_BOOK_ACTION_LINKS']);
    }
}
