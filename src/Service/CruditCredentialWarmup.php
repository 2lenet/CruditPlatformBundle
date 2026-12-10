<?php

namespace Lle\CruditPlatformBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Contracts\CredentialWarmupInterface;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CredentialBundle\Service\CredentialWarmupTrait;
use Lle\CruditBundle\Contracts\ActionInterface;
use Lle\CruditBundle\Contracts\BrickConfigInterface;
use Lle\CruditBundle\Contracts\CrudConfigInterface;
use Lle\CruditBundle\Dto\Action\DropdownAction;
use Lle\CruditBundle\Dto\Action\ListAction;
use Lle\CruditBundle\Dto\Field\Field;
use Lle\CruditBundle\Security\DefaultRoleGenerator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

class CruditCredentialWarmup implements CredentialWarmupInterface
{
    use CredentialWarmupTrait;

    public function __construct(
        #[AutowireIterator('crudit.config')] protected iterable $cruditConfigs,
        protected CredentialRepository $credentialRepository,
        protected EntityManagerInterface $entityManager,
        protected CredentialFactory $credentialFactory,
    ) {
    }

    public function warmUp(): void
    {
        /** @var CrudConfigInterface $cruditConfig */
        foreach ($this->cruditConfigs as $cruditConfig) {
            /** @var string $rubrique */
            $rubrique = $cruditConfig->getName();

            foreach (CrudConfigInterface::BASIC_ACTIONS_KEYS as $role => $label) {
                $this->createRoleForAction($cruditConfig, $role, $rubrique, $label);
            }

            // Page Roles
            foreach (CrudConfigInterface::BASIC_FIELDS_KEYS as $key) {
                $this->createRoleForFields($cruditConfig, $key, $rubrique);
            }

            foreach ($cruditConfig::ADDITIONAL_FIELDS_KEYS as $key) {
                $this->createRoleForFields($cruditConfig, $key, $rubrique);
            }

            // Actions Roles: the actions without setRole() have a default role, created like the others
            $this->createCredentialsForActions(
                $rubrique,
                $this->withDefaultRoles($rubrique, $cruditConfig->getListActions()),
                fn(ActionInterface $action): string => $action instanceof ListAction && $action->isBatch()
                    ? 'credential.action_batch.list'
                    : 'credential.action.list',
            );
            $this->createCredentialsForActions(
                $rubrique,
                $this->withDefaultRoles($rubrique, $cruditConfig->getItemActions()),
                fn(): string => 'credential.action.item',
            );
            $this->createCredentialsForActions(
                $rubrique,
                $this->withDefaultRoles($rubrique, $cruditConfig->getShowActions()),
                fn(): string => 'credential.action.show',
            );

            // Tabs Roles: the tabs and their bricks without setRole() have a default role.
            // Limit: the actions added to the bricks of a page (getBrickConfigs()) are not read, see the README.
            $tabConfig = $cruditConfig->getTabConfig();
            if ($tabConfig?->getTabs()) {
                DefaultRoleGenerator::applyToTabConfig($rubrique, $tabConfig);

                foreach ($tabConfig->getTabs() as $tabs) {
                    if ($tabs->getRole()) {
                        $this->checkAndCreateCredential(
                            $tabs->getRole(),
                            $rubrique,
                            $tabs->getLabel(),
                            type: 'credential.tab',
                        );
                    }

                    foreach ($tabs->getBricks() as $brick) {
                        $this->createCredentialsForBrickActions($cruditConfig, $brick);

                        if ($brick->getRole()) {
                            $this->checkAndCreateCredential(
                                $brick->getRole(),
                                $rubrique,
                                $tabs->getLabel(),
                                type: $brick->getTitle() ?? (
                                    'credential.' . strtolower(DefaultRoleGenerator::brickType($brick))
                                ),
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Gives their default role to the actions without role (the dropdowns included) and returns them flat.
     *
     * @param array<ActionInterface|ActionInterface[]> $actions the actions of a dropdown are grouped
     * @return ActionInterface[]
     */
    private function withDefaultRoles(string $rubrique, array $actions): array
    {
        DefaultRoleGenerator::applyToActions($rubrique, $actions, $this->cruditConfigs);

        $flat = [];
        foreach ($actions as $action) {
            if ($action instanceof DropdownAction || is_array($action)) {
                if ($action instanceof DropdownAction && $action->getRole()) {
                    $flat[] = $action;
                }

                array_push(
                    $flat,
                    ...$this->withDefaultRoles($rubrique, $action instanceof DropdownAction ? $action->getActions() : $action),
                );
            } else {
                $flat[] = $action;
            }
        }

        return $flat;
    }

    /**
     * The actions added to a brick of a tab (list, links, sublist) have a default role too.
     */
    private function createCredentialsForBrickActions(CrudConfigInterface $cruditConfig, BrickConfigInterface $brick): void
    {
        $rubrique = DefaultRoleGenerator::brickCrudName($cruditConfig, $brick);
        if (!$rubrique) {
            return;
        }

        $this->createCredentialsForActions(
            $rubrique,
            $this->withDefaultRoles($rubrique, DefaultRoleGenerator::brickActions($brick)),
            fn(ActionInterface $action): string => $action instanceof ListAction && $action->isBatch()
                ? 'credential.action_batch.list'
                : 'credential.action.item',
        );
    }

    /**
     * @param ActionInterface[] $actions
     * @param callable(ActionInterface): string $type
     */
    private function createCredentialsForActions(string $rubrique, array $actions, callable $type): void
    {
        foreach ($actions as $action) {
            // a dropdown has no path, only its own role
            if ($action instanceof DropdownAction) {
                $roles = [$action->getRole()];
                $routeRole = null;
            } else {
                $roles = [$action->getPath()->getRole(), $action->getRole()];
                // the role of the route of a crud is created by this crud (createRoleForAction()), not to be overwritten
                $routeRole = DefaultRoleGenerator::crudRouteRole($this->cruditConfigs, $action->getPath()->getRoute());
            }

            foreach ($roles as $role) {
                if ($role && $role !== $routeRole) {
                    $this->checkAndCreateCredential($role, $rubrique, $action->getLabel(), type: $type($action));
                }
            }
        }
    }

    public function createRoleForAction(
        CrudConfigInterface $crudConfig,
        string $role,
        string $rubrique,
        string $label,
    ): void {
        $this->checkAndCreateCredential(
            strtoupper('ROLE_' . $crudConfig->getName() . '_' . $role),
            $rubrique,
            strtolower('action.' . $label),
            type: 'credential.action',
        );
    }

    public function createRoleForFields(CrudConfigInterface $cruditConfig, string $key, string $rubrique): void
    {
        foreach ($cruditConfig->getFields($key) as $field) {
            $fields = $field instanceof Field ? [$field] : $field;

            /** @var Field $subField */
            foreach ($fields as $subField) {
                if ($subField->getRole()) {
                    $this->checkAndCreateCredential(
                        $subField->getRole(),
                        $rubrique,
                        $subField->getLabel(),
                        type: 'credential.field',
                    );
                }

                if ($subField->getOptions() && array_key_exists('editRole', $subField->getOptions())) {
                    $this->checkAndCreateCredential(
                        $subField->getOptions()['editRole'],
                        $rubrique,
                        $subField->getLabel(),
                        type: 'credential.eip'
                    );
                }
            }
        }
    }
}
