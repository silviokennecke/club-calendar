<?php

declare(strict_types=1);

namespace App\Permission;

final class ScopeResolver
{
    /**
     * Transitive closure over requires(), unique and sorted by value.
     *
     * @param iterable<Scope> $scopes
     *
     * @return list<Scope>
     */
    public function resolve(iterable $scopes): array
    {
        $seen = [];
        $stack = [];
        foreach ($scopes as $scope) {
            $stack[] = $scope;
        }
        while ($stack) {
            $scope = array_pop($stack);
            if (isset($seen[$scope->value])) {
                continue;
            }
            $seen[$scope->value] = $scope;
            foreach ($scope->requires() as $dep) {
                $stack[] = $dep;
            }
        }
        ksort($seen);

        return array_values($seen);
    }

    /** @throws \LogicException on a dependency cycle (message names the path) */
    public function assertAcyclic(): void
    {
        $state = [];
        foreach (Scope::cases() as $scope) {
            $this->visit($scope, $state, []);
        }
    }

    /**
     * @param array<string, int> $state 1 = in progress, 2 = done
     * @param list<string>       $path
     */
    private function visit(Scope $scope, array &$state, array $path): void
    {
        $path[] = $scope->value;
        if (1 === ($state[$scope->value] ?? 0)) {
            throw new \LogicException('Scope dependency cycle: '.implode(' -> ', $path));
        }
        if (2 === ($state[$scope->value] ?? 0)) {
            return;
        }
        $state[$scope->value] = 1;
        foreach ($scope->requires() as $dep) {
            $this->visit($dep, $state, $path);
        }
        $state[$scope->value] = 2;
    }
}
