<?php

namespace Cesurapp\ApiBundle\Tests\Response;

use Cesurapp\ApiBundle\Doctrine\DoctrineORMQuerySourceIterator;
use Cesurapp\ApiBundle\Doctrine\QueryPaginator;
use Cesurapp\ApiBundle\Tests\_App\Entity\Tag;
use Cesurapp\ApiBundle\Tests\_App\Entity\User;
use Cesurapp\ApiBundle\Tests\_App\Resources\UserResource;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pagination (offset + cursor), filter, sort and export of an ApiResponse, against a real database.
 *
 * Users: 1 red, 2 red, 3 blue, 4 red, 5 (no team) — emails a1@x.test … a5@x.test.
 * Tags: user 1 → a, b, c; user 2 → d; user 4 → e, f.
 */
class ApiResponsePaginationTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine')->getManager();
        $schemaTool = new SchemaTool($em);
        $schemaTool->dropDatabase();
        $schemaTool->updateSchema($em->getMetadataFactory()->getAllMetadata());

        $tags = [0 => ['a', 'b', 'c'], 1 => ['d'], 3 => ['e', 'f']];
        foreach (['red', 'red', 'blue', 'red', null] as $i => $team) {
            $user = new User();
            $user->setEmail(sprintf('a%d@x.test', $i + 1));
            $user->setTeam($team);
            foreach ($tags[$i] ?? [] as $name) {
                new Tag($user, $name);
            }
            $em->persist($user);
        }
        $em->flush();
        $em->clear();

        UserResource::$preloaded = [];
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        restore_exception_handler();
    }

    public function testOffsetPagination(): void
    {
        $body = $this->json('/v1/users?page=2');

        $this->assertSame([3, 4], array_column($body['data'], 'id'));
        $this->assertSame(['max' => 2, 'prev' => 1, 'next' => 3, 'current' => 2, 'total' => 5], $body['pager']);
        $this->assertSame(['success' => ['Listed']], $body['message']);
    }

    public function testPageAndMaxAreKeptInRange(): void
    {
        $this->assertSame(1, $this->json('/v1/users?page=0')['pager']['current']);
        $this->assertSame(1, $this->json('/v1/users?page=-3')['pager']['current']);
        $this->assertSame(2, $this->json('/v1/users?max=0')['pager']['max']);
        $this->assertSame(2, $this->json('/v1/users?max=-5')['pager']['max']);
        $this->assertSame(100, $this->json('/v1/users?max=5000')['pager']['max']);
        $this->assertSame([], $this->json('/v1/users?page=9223372036854775807')['data']);
    }

    /**
     * Equal team values are ordered by id, in the requested direction: OFFSET pages stay stable.
     */
    public function testSortHasIdTieBreaker(): void
    {
        $this->assertSame([5, 3, 1, 2, 4], array_column($this->json('/v1/users?sort_by=team&sort=ASC&max=100')['data'], 'id'));
        $this->assertSame([4, 2, 1, 3, 5], array_column($this->json('/v1/users?sort_by=team&sort=DESC&max=100')['data'], 'id'));
    }

    public function testFilter(): void
    {
        $this->assertSame([3], array_column($this->json('/v1/users?filter[email]=a3')['data'], 'id'));
        $this->assertSame([1, 2, 3, 4], array_column($this->json('/v1/users?max=100&filter[team][]=red&filter[team][]=blue')['data'], 'id'));
        $this->assertSame([2, 3], array_column($this->json('/v1/users?filter[createdRange][from]=2&filter[createdRange][to]=3')['data'], 'id'));
        $this->assertCount(5, $this->json('/v1/users?max=100&filter[createdRange]=5')['data']);
    }

    public function testFilterValueOfTheWrongShapeIsABadRequest(): void
    {
        $response = $this->request('/v1/users?filter[email][]=a1');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid value for filter "email".', json_decode($response->getContent(), true)['message']);
    }

    public function testFilterRejectingTheValueIsABadRequest(): void
    {
        $response = $this->request('/v1/users?filter[id]=abc');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Invalid ID: "abc".', json_decode($response->getContent(), true)['message']);
    }

    public function testCursorPagination(): void
    {
        $page = $this->json('/v1/users/cursor');
        $this->assertSame([5, 4], array_column($page['data'], 'id'));
        $this->assertSame(['max' => 2, 'next' => '4', 'sort' => 'DESC'], $page['pager']);

        $page = $this->json('/v1/users/cursor?cursor=4');
        $this->assertSame([3, 2], array_column($page['data'], 'id'));
        $this->assertSame('2', $page['pager']['next']);

        $page = $this->json('/v1/users/cursor?cursor=2');
        $this->assertSame([1], array_column($page['data'], 'id'));
        $this->assertNull($page['pager']['next']);

        $page = $this->json('/v1/users/cursor?sort=ASC&cursor=3');
        $this->assertSame([4, 5], array_column($page['data'], 'id'));
    }

    public function testCursorPageIgnoresSortBy(): void
    {
        $this->assertSame([5, 4], array_column($this->json('/v1/users/cursor?sort_by=email&sort=DESC')['data'], 'id'));
    }

    /**
     * `cursor: 'email'`: ordered by the email and paged on it, whatever the ids are.
     */
    public function testCursorOnANamedField(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->find(User::class, 1)->setEmail('z1@x.test');
        $em->flush();
        $em->clear();

        $page = $this->json('/v1/users/cursor-email');
        $this->assertSame([1, 5], array_column($page['data'], 'id'));
        $this->assertSame('a5@x.test', $page['pager']['next']);

        $page = $this->json('/v1/users/cursor-email?cursor=a5@x.test');
        $this->assertSame([4, 3], array_column($page['data'], 'id'));

        $page = $this->json('/v1/users/cursor-email?cursor=a3@x.test');
        $this->assertSame([2], array_column($page['data'], 'id'));
        $this->assertNull($page['pager']['next']);

        $this->assertSame([2, 3], array_column($this->json('/v1/users/cursor-email?sort=ASC')['data'], 'id'));
    }

    /**
     * `cursor: ['team', 'id']`: the teams ascending, the newest user first within each; a page may end one team and start
     * the next, and none of its users is repeated or left out.
     */
    public function testCursorInGroups(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->find(User::class, 5)->setTeam('a team: 1');
        $em->flush();
        $em->clear();

        $page = $this->json('/v1/users/cursor-team');
        $this->assertSame([5, 3], array_column($page['data'], 'id'));
        $this->assertSame('blue:3', $page['pager']['next']);

        $page = $this->json('/v1/users/cursor-team?cursor=blue:3');
        $this->assertSame([4, 2], array_column($page['data'], 'id'));
        $this->assertSame('red:2', $page['pager']['next']);

        $page = $this->json('/v1/users/cursor-team?cursor=red:2');
        $this->assertSame([1], array_column($page['data'], 'id'));
        $this->assertNull($page['pager']['next']);

        // The group's own text may hold the separator; `sort` turns the users within a team, never the teams
        $next = $this->json('/v1/users/cursor-team?max=1')['pager']['next'];
        $this->assertSame([3, 4], array_column($this->json('/v1/users/cursor-team?cursor='.rawurlencode($next))['data'], 'id'));
        $this->assertSame([5, 3, 1, 2, 4], array_column($this->json('/v1/users/cursor-team?sort=ASC&max=100')['data'], 'id'));
    }

    public function testInvalidCursorIsABadRequest(): void
    {
        $this->assertSame(400, $this->request('/v1/users/cursor?cursor=abc')->getStatusCode());
        $this->assertSame(400, $this->request('/v1/users/cursor-team?cursor=red')->getStatusCode());
        $this->assertSame(400, $this->request('/v1/users/cursor-team?cursor=red:abc')->getStatusCode());
    }

    public function testQueryObjectIsPaginatedAndNotFiltered(): void
    {
        $body = $this->json('/v1/users/query?filter[email]=a3&sort_by=email&page=2');

        $this->assertSame([3, 4], array_column($body['data'], 'id'));
    }

    /**
     * The list's filters stay and its sort does not: an export is written newest first, by identifier.
     */
    public function testExportMatchesFieldsCaseInsensitively(): void
    {
        $csv = $this->export('/v1/users?export=csv&export_field[]=ID&export_field[]=EMAIL&filter[team][]=red&sort_by=email&sort=ASC');

        $this->assertSame(['ID,Email', '4,a4@x.test', '2,a2@x.test', '1,a1@x.test'], $csv);
    }

    /**
     * An export pages on its QueryBuilder: a Query list answers ?export with its JSON page.
     */
    public function testExportOfAQueryIsIgnored(): void
    {
        $response = $this->request('/v1/users/query?export=csv');

        $this->assertNotInstanceOf(StreamedResponse::class, $response);
        $this->assertSame([1, 2], array_column(json_decode((string) $response->getContent(), true)['data'], 'id'));
    }

    /**
     * An export reads its list a page at a time, each page a query of its own: a row deleted between two pages,
     * while the worker served another request, is not written.
     */
    public function testExportReadsItsListAPageAtATime(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $builder = $em->createQueryBuilder()->select('u')->from(User::class, 'u');

        $ids = [];
        foreach (new DoctrineORMQuerySourceIterator($builder, ['id'], [], pageSize: 2) as $row) {
            $ids[] = $row['id'];
            if (2 === count($ids)) {
                $em->getConnection()->executeStatement('DELETE FROM users WHERE id = 3');
            }
        }

        $this->assertSame([5, 4, 2, 1], $ids);
    }

    /**
     * A page is read as arrays: while the export runs no user or tag enters the identity map, and what the request held
     * before stays managed.
     */
    public function testAnExportMapsNoEntity(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $held = $em->find(User::class, 3);
        $builder = $em->createQueryBuilder()->select('u', 't')->from(User::class, 'u')->leftJoin('u.tags', 't');

        $ids = [];
        foreach (new DoctrineORMQuerySourceIterator($builder, ['id'], [], fetchJoin: true, pageSize: 2) as $row) {
            $ids[] = $row['id'];
            $this->assertSame([User::class => 1], array_filter(array_map('count', $em->getUnitOfWork()->getIdentityMap())));
        }

        $this->assertSame([5, 4, 3, 2, 1], $ids);
        $this->assertTrue($em->contains($held));
    }

    /**
     * An exporter gets the whole row with its value: a column the row does not hold is computed from the rest.
     */
    public function testAnExporterReadsTheRow(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $builder = $em->createQueryBuilder()->select('u')->from(User::class, 'u')->where('u.id IN (1, 3)');
        $domain = ['exporter' => static fn ($value, array $user) => $value ?? substr($user['email'], strpos($user['email'], '@') + 1)];

        $rows = iterator_to_array(new DoctrineORMQuerySourceIterator($builder, ['id', 'domain'], ['domain' => $domain]), false);

        $this->assertSame([['id' => 3, 'domain' => 'x.test'], ['id' => 1, 'domain' => 'x.test']], $rows);
    }

    /**
     * A date is written as the database holds it, in UTC, whatever zone the value came in.
     */
    public function testAnExportWritesDatesInUtc(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $builder = $em->createQueryBuilder()->select('u')->from(User::class, 'u')->where('u.id = 1');
        $at = ['exporter' => static fn () => new \DateTimeImmutable('2026-11-29 16:02:03', new \DateTimeZone('Europe/Istanbul'))];

        $rows = iterator_to_array(new DoctrineORMQuerySourceIterator($builder, ['id', 'at'], ['at' => $at]), false);

        $this->assertSame([['id' => 1, 'at' => '2026-11-29 13:02:03']], $rows);
    }

    /**
     * Export belongs to paginated lists: on another endpoint ?export is ignored, not a TypeError.
     */
    public function testExportIsIgnoredOnANonPaginatedResponse(): void
    {
        $response = $this->request('/v1/users/3?export=csv');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['data' => ['id' => 3, 'email' => 'a3@x.test', 'team' => 'blue', 'tags' => []], 'message' => ['info' => ['Found']]], json_decode($response->getContent(), true));
    }

    /**
     * A fetch-joined collection returns a SQL row per tag: the page still holds max whole users,
     * each with all of its tags, and the total counts users, not rows.
     */
    public function testFetchJoinedCollectionPagesWholeEntities(): void
    {
        $page = $this->json('/v1/users/with-tags');
        $this->assertSame([1, 2], array_column($page['data'], 'id'));
        $this->assertSame([['a', 'b', 'c'], ['d']], array_column($page['data'], 'tags'));
        $this->assertSame(['max' => 2, 'prev' => null, 'next' => 2, 'current' => 1, 'total' => 5], $page['pager']);

        $page = $this->json('/v1/users/with-tags?page=2');
        $this->assertSame([3, 4], array_column($page['data'], 'id'));
        $this->assertSame([[], ['e', 'f']], array_column($page['data'], 'tags'));

        $page = $this->json('/v1/users/with-tags?page=3');
        $this->assertSame([5], array_column($page['data'], 'id'));
        $this->assertNull($page['pager']['next']);
    }

    /**
     * Why a to-many join needs the distinct-id strategy: a plain LIMIT cuts SQL rows, not users.
     */
    public function testQueryPaginatorStrategies(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $query = $em->createQueryBuilder()->select('u', 't')->from(User::class, 'u')->leftJoin('u.tags', 't')->orderBy('u.id');

        $this->assertSame([1, 2, 3], array_map(static fn (User $u) => $u->getId(), new QueryPaginator(true)->items($query, 0, 3)));
        $this->assertSame(5, new QueryPaginator(true)->count($query));

        $em->clear();
        $this->assertSame([1], array_map(static fn (User $u) => $u->getId(), new QueryPaginator(false)->items($query, 0, 3)));

        // Without a join both strategies agree
        $plain = $em->createQueryBuilder()->select('u')->from(User::class, 'u')->where('u.team = :team')->setParameter('team', 'red')->orderBy('u.id');
        $this->assertSame([2, 4], array_map(static fn (User $u) => $u->getId(), new QueryPaginator(false)->items($plain, 1, 5)));
        $this->assertSame(3, new QueryPaginator(false)->count($plain));
        $this->assertSame([], new QueryPaginator(true)->items($plain, 10, 5));
    }

    /**
     * A fetch-joined collection repeats a user's row per tag: the export's pages are taken over distinct users,
     * and every user is written once with all of its tags.
     */
    public function testExportOfAFetchJoinedCollection(): void
    {
        $csv = $this->export('/v1/users/with-tags?export=csv&export_field[]=id&export_field[]=tags');

        $this->assertSame(['ID,Tags', '5,', '4,e|f', '3,', '2,d', '1,a|b|c'], $csv);
    }

    public function testValueObjectsWithoutResource(): void
    {
        $body = $this->json('/v1/value-objects');

        $this->assertSame('warning', $body['type']);
        $this->assertSame('2020-01-02 03:04:05.000000', $body['at']['date']);
    }

    public function testPreloadReceivesAllItemsOnce(): void
    {
        $this->json('/v1/users?max=3');

        $this->assertCount(1, UserResource::$preloaded);
        $this->assertCount(3, UserResource::$preloaded[0]);
        $this->assertContainsOnlyInstancesOf(User::class, UserResource::$preloaded[0]);
    }

    private function request(string $uri): Response
    {
        return self::$kernel->handle(Request::create($uri));
    }

    private function json(string $uri): array
    {
        $response = $this->request($uri);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode($response->getContent(), true);
    }

    /**
     * The CSV's lines, after the byte order mark every CSV export opens with.
     *
     * @return list<string>
     */
    private function export(string $uri): array
    {
        $response = $this->request($uri);
        $this->assertInstanceOf(StreamedResponse::class, $response);

        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();
        $this->assertStringStartsWith("\u{FEFF}", $csv);

        return array_values(array_filter(array_map('trim', explode("\n", substr($csv, 3)))));
    }
}
