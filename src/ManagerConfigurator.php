<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Filter\SQLFilter;

use function array_keys;

/**
 * Configurator for an EntityManager
 */
class ManagerConfigurator
{
    /**
     * @param string[]                           $enabledFilters
     * @param array<string,array<string,string>> $filtersParameters
     */
    public function __construct(
        private readonly array $enabledFilters = [],
        private readonly array $filtersParameters = [],
    ) {
    }

    /**
     * Create a connection by name.
     *
     * @return void
     */
    public function configure(EntityManagerInterface $entityManager)
    {
        $this->enableFilters($entityManager);
    }

    /**
     * Restores the configured filters of an entity manager that is already in use.
     *
     * Suspended filters are dropped, every enabled filter is disabled, so the filters enabled at runtime are
     * removed and the parameters set at runtime are lost, then the configured filters are enabled again.
     *
     * Only the filters from the configuration are restored. A subclass that enables more filters in configure()
     * must also override this method.
     */
    public function resetFilters(EntityManagerInterface $entityManager): void
    {
        // Without a filter collection, no filter was enabled, suspended or configured
        if (! $entityManager->hasFilters()) {
            return;
        }

        $filterCollection = $entityManager->getFilters();

        // Enabling a suspended filter drops the suspended instance, so restore() cannot bring it back later
        foreach (array_keys($filterCollection->getSuspendedFilters()) as $filter) {
            $filterCollection->enable($filter);
        }

        foreach (array_keys($filterCollection->getEnabledFilters()) as $filter) {
            $filterCollection->disable($filter);
        }

        $this->enableFilters($entityManager);
    }

    /**
     * Enables filters for a given entity manager
     */
    private function enableFilters(EntityManagerInterface $entityManager): void
    {
        if (empty($this->enabledFilters)) {
            return;
        }

        $filterCollection = $entityManager->getFilters();
        foreach ($this->enabledFilters as $filter) {
            $this->setFilterParameters($filter, $filterCollection->enable($filter));
        }
    }

    /**
     * Sets default parameters for a given filter
     */
    private function setFilterParameters(string $name, SQLFilter $filter): void
    {
        if (empty($this->filtersParameters[$name])) {
            return;
        }

        $parameters = $this->filtersParameters[$name];
        foreach ($parameters as $paramName => $paramValue) {
            $filter->setParameter($paramName, $paramValue);
        }
    }
}
