<?php

declare(strict_types=1);

namespace Lle\CruditPlatformBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CruditBundle\Contracts\DatasourceInterface;
use Lle\CruditBundle\Contracts\LayoutElementInterface;
use Lle\CruditBundle\Contracts\MenuProviderInterface;
use Lle\CruditBundle\Crud\AbstractCrudConfig;
use Lle\CruditBundle\Dto\Layout\LinkElement;
use Lle\CruditBundle\Dto\Path;
use Lle\CruditBundle\Provider\ConfigProvider;
use Lle\CruditBundle\Registry\MenuRegistry;
use Lle\CruditPlatformBundle\Service\FrontMenuCredentialWarmup;
use PHPUnit\Framework\TestCase;

/**
 * The warmup creates the credentials of the elements of the menu that have a role of their own.
 */
class FrontMenuCredentialWarmupTest extends TestCase
{
    /** @return array<string, string> role => type */
    private function warmUp(array $entries): array
    {
        $config = new class ($this->createStub(DatasourceInterface::class)) extends AbstractCrudConfig {
            public function __construct(DatasourceInterface $datasource)
            {
                $this->datasource = $datasource;
            }

            public function getFields(string $key): array
            {
                return [];
            }

            public function getName(): string
            {
                return 'BOOK';
            }

            public function getRootRoute(): string
            {
                return 'app_crudit_book';
            }
        };
        $provider = new class ($entries) implements MenuProviderInterface {
            public function __construct(private readonly array $entries)
            {
            }

            public function getMenuEntry(): array
            {
                return $this->entries;
            }
        };
        $configs = [$config];

        $warmup = new class (
            new MenuRegistry([$provider], new ConfigProvider($configs)),
            $this->createStub(CredentialRepository::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CredentialFactory::class),
            $configs,
        ) extends FrontMenuCredentialWarmup {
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

    public function testAParentWithoutRoleCreatesNoCredential(): void
    {
        $parent = LinkElement::new('menu.library', null)->setId('menu-library');
        $child = LinkElement::new('menu.help', Path::new('app_help'))->setId('menu-help')->setParent('menu-library');

        $roles = $this->warmUp([$parent, $child]);

        self::assertSame(['ROLE_MENU_HELP' => 'credential.submenu'], $roles);
    }

    public function testALinkToTheRouteOfACrudDoesNotOverwriteItsCredential(): void
    {
        $list = LinkElement::new('menu.books', Path::new('app_crudit_book_index'))->setId('menu-books');
        $home = LinkElement::new('menu.home', Path::new('home'))->setId('menu-home');

        $roles = $this->warmUp([$list, $home]);

        self::assertSame(['ROLE_MENU_HOME' => 'credential.menu'], $roles);
    }

    public function testAnElementThatIsNotAnAbstractLayoutElementIsIgnored(): void
    {
        $custom = $this->createStub(LayoutElementInterface::class);
        $custom->method('getChildren')->willReturn([]);
        $custom->method('getParent')->willReturn(null);
        $custom->method('getPriority')->willReturn(0);

        self::assertSame([], $this->warmUp([$custom]));
    }

    public function testTheChildrenOfEveryLevelAreRead(): void
    {
        $level1 = LinkElement::new('menu.library', null)->setId('menu-library');
        $level2 = LinkElement::new('menu.help', Path::new('app_help'));
        $level2->setId('menu-help')->setParent('menu-library');
        $level3 = LinkElement::new('menu.faq', Path::new('app_faq'));
        $level3->setId('menu-faq');
        $level2->add($level3);

        $roles = $this->warmUp([$level1, $level2]);

        self::assertSame('credential.submenu', $roles['ROLE_MENU_FAQ']);
    }
}
