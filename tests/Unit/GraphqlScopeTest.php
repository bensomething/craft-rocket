<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Graphql;
use PHPUnit\Framework\TestCase;

class GraphqlScopeTest extends TestCase
{
    public function testGivesReadAccessToEachKindOfContent(): void
    {
        $scope = Graphql::buildScope(
            sites: ['site-a'],
            sections: ['news', 'pages'],
            nestedEntryFields: ['matrix'],
            volumes: ['images'],
            categoryGroups: ['topics'],
            tagGroups: ['tags'],
            globalSets: ['footer'],
        );

        $this->assertSame([
            'sites.site-a:read',
            'sections.news:read',
            'sections.pages:read',
            'nestedentryfields.matrix:read',
            'volumes.images:read',
            'categorygroups.topics:read',
            'taggroups.tags:read',
            'globalsets.footer:read',
        ], $scope);
    }

    public function testOnlyEverReadsAndNeverIncludesUsers(): void
    {
        $scope = Graphql::buildScope(['s'], ['a'], ['m'], ['v'], ['c'], ['t'], ['g']);

        foreach ($scope as $component) {
            $this->assertStringEndsWith(':read', $component);
            $this->assertStringStartsNotWith('usergroups.', $component);
        }
    }

    public function testListsEachUidOnce(): void
    {
        $this->assertSame(['sites.a:read', 'sections.b:read'], Graphql::buildScope(['a', 'a'], ['b', 'b']));
    }

    public function testGraphqlSectionsDefaultToAllAndCleanLikeRebuildSections(): void
    {
        $settings = new Settings(['graphqlSections' => ['', 'news']]);
        $settings->validate();

        $this->assertSame('*', (new Settings())->graphqlSections);
        $this->assertSame(['news'], $settings->graphqlSections);
        $this->assertNull((new Settings())->schemaUid);
    }
}
