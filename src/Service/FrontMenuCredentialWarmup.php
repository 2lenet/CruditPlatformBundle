<?php

namespace Lle\CruditPlatformBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Contracts\CredentialWarmupInterface;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CredentialBundle\Service\CredentialWarmupTrait;
use Lle\CruditBundle\Contracts\LayoutElementInterface;
use Lle\CruditBundle\Dto\Layout\AbstractLayoutElement;
use Lle\CruditBundle\Dto\Layout\LinkElement;
use Lle\CruditBundle\Registry\MenuRegistry;
use Lle\CruditBundle\Security\DefaultRoleGenerator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

class FrontMenuCredentialWarmup implements CredentialWarmupInterface
{
    use CredentialWarmupTrait;

    public function __construct(
        protected MenuRegistry $menuRegistry,
        protected CredentialRepository $credentialRepository,
        protected EntityManagerInterface $entityManager,
        protected CredentialFactory $credentialFactory,
        #[AutowireIterator('crudit.config')] protected iterable $cruditConfigs = [],
    ) {
    }

    public function warmUp(): void
    {
        foreach ($this->menuRegistry->getElements('') as $menuItem) {
            $this->createCredentials($menuItem, 'credential.menu');
        }
    }

    /** The children are created at every level, the entries of a menu may have more than two. */
    private function createCredentials(LayoutElementInterface $element, string $type): void
    {
        $this->createCredentialForElement($element, $type);

        foreach ($element->getChildren() as $child) {
            $this->createCredentials($child, 'credential.submenu');
        }
    }

    private function createCredentialForElement(LayoutElementInterface $element, string $type): void
    {
        // no role of its own (parent of a menu, title, separator, element that is not an AbstractLayoutElement...)
        if (!$element instanceof AbstractLayoutElement || !$element->hasRole()) {
            return;
        }

        // the role of the route of a crud is created by this crud (CruditCredentialWarmup), not to be overwritten
        if ($element->getRole() === $this->getCrudRouteRole($element)) {
            return;
        }

        /** @var class-string $class */
        $class = get_class($element);

        $this->checkAndCreateCredential(
            $element->getRole(),
            'MENU',
            // @phpstan-ignore method.notFound
            method_exists($class, 'getLibelle') ? $element->getLibelle() : $element->getId(),
            type: $type,
        );
    }

    private function getCrudRouteRole(LayoutElementInterface $element): ?string
    {
        $route = $element instanceof LinkElement ? $element->getPath()?->getRoute() : null;

        return DefaultRoleGenerator::crudRouteRole($this->cruditConfigs, $route);
    }
}
