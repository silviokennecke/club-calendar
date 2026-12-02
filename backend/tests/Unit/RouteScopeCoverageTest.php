<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Drift guard for the scope model: every `/api` route must enforce a scope or be listed (with a reason) in
 * {@see self::ALLOWED}. A new route without a check fails here, so it is staff-only by decision, not by accident.
 *
 * Heuristic (source scan, no request is made): a route counts as checked when its action carries an `#[IsGranted]`
 * attribute (method or class) whose attribute maps to a scope (the CLUB_* / CALENDAR_* voter constants other than
 * CLUB_ANY_MEMBER, or `scope:<value>`), or when the action body calls `requireScope(`, `hasScope(`,
 * `denyAccessUnlessGranted(`, `requireClubScope(` or reads `->effective(`. This proves a check EXISTS, not that it is
 * the right one: the right scope per route is asserted by the scope matrix tests (ClubScopeTest, EventScopeTest,
 * CalendarRoleAccessTest, ResourceScopeTest, McpCalendarMemberTest, MemberRoleTest).
 */
class RouteScopeCoverageTest extends KernelTestCase
{
    /** IsGranted attributes that map to exactly one scope (see the voters). */
    private const array SCOPE_ATTRIBUTES = [
        'CLUB_MEMBER', 'CLUB_EDITOR', 'CLUB_ADMIN', 'CLUB_CALENDAR_ACCESS', 'CLUB_DELETE',
        'CALENDAR_MEMBER', 'CALENDAR_EDITOR', 'CALENDAR_ADMIN',
    ];

    private const array SOURCE_MARKERS = ['requireScope(', 'hasScope(', 'denyAccessUnlessGranted(', 'requireClubScope(', '->effective('];

    /** "METHOD path" regex => reason the route needs no scope. */
    private const array ALLOWED = [
        '#^\S+ /api/auth/#' => 'account of the signed-in user (or public sign-in step); no club data',
        '#^\S+ /api/(health|legal|oauth|mcp)(/|$)#' => 'public or own OAuth/MCP protocol endpoint; MCP tools check scopes themselves (McpCalendarMemberTest)',
        '#^\S+ /api/feed/#' => 'public feed endpoints (secret/visibility rules) and own-data claim/membership/personal feed',
        '#^\S+ /api/map(box)?/#' => 'geocoding, map tiles and public static images; no club data',
        '#^\S+ /api/__test/#' => 'test-only probe route (test environment)',
        '#^GET /api/permissions/scopes$#' => 'static scope registry, identical for everybody',
        '#^(GET|POST) /api/clubs$#' => 'own clubs / create a club (quota, RESTRICT_CLUB_CREATION)',
        '#^\S+ /api/invitations(/|$)#' => 'invitations of the signed-in user by verified address or mail token',
        '#^\S+ /api/holiday-sources/#' => 'HolidaySourceController::language() requires calendar.holidays.manage on some calendar',
        '#^GET /api/clubs/\{clubId\}$#' => 'own-data allow-list: any member (minimal shape for plain members)',
        '#^GET /api/clubs/\{clubId\}/my-(permissions|feeds|events)(/\{eventId\})?$#' => 'own data of any member',
        '#^(GET|PUT) /api/clubs/\{clubId\}/my-subscription$#' => 'own data of any member',
        '#^POST /api/clubs/\{clubId\}/my-subscription/rotate-secret$#' => 'own data of any member',
        '#^DELETE /api/clubs/\{clubId\}/members/\{userId\}$#' => 'leave the club; removing others needs club.permissions.manage (controller + service)',
        '#^GET /api/clubs/\{clubId\}/resources(/\{id\}/events)?$#' => 'any member; ResourceAccess filters by resource.calendar.read/details',
        '#^(PUT|DELETE) /api/clubs/\{clubId\}/resources/\{resourceId\}/favorite$#' => 'own data; only resources the user may see',
    ];

    public function testEveryApiRouteEnforcesAScopeOrIsAllowListed(): void
    {
        self::bootKernel();
        $router = static::getContainer()->get(RouterInterface::class);

        $unchecked = [];
        $used = [];
        $checked = 0;
        foreach ($router->getRouteCollection() as $name => $route) {
            $path = $route->getPath();
            if (!str_starts_with($path, '/api')) {
                continue;
            }
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                $label = "$method $path";
                $allowed = false;
                foreach (array_keys(self::ALLOWED) as $pattern) {
                    if (preg_match($pattern, $label)) {
                        $allowed = true;
                        $used[$pattern] = true;
                    }
                }
                if ($allowed) {
                    continue;
                }
                if (!$this->enforcesScope((string) $route->getDefault('_controller'))) {
                    $unchecked[] = "$label ($name)";
                    continue;
                }
                ++$checked;
            }
        }

        self::assertSame([], $unchecked, "Routes without a scope check (add requireScope()/an IsGranted voter, or an ALLOWED entry with a reason):\n".implode("\n", $unchecked));
        self::assertGreaterThan(70, $checked);
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_keys($used))), 'Stale ALLOWED entries that match no route');
    }

    /**
     * Every MCP tool reaches its club or calendar only through McpContext, which demands `club.mcp.access`
     * (club(), clubForCalendarAccess(), calendar(), writableCalendar(), accessibleClubIds()); a tool with an own
     * lookup or role check would bypass that ceiling.
     */
    public function testEveryMcpToolGoesThroughTheMcpAccessCeiling(): void
    {
        $files = glob(\dirname(__DIR__, 2).'/src/Mcp/Tool/*Tool.php') ?: [];
        self::assertGreaterThan(20, \count($files));
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            self::assertMatchesRegularExpression(
                '/context->(club|clubForCalendarAccess|calendar|writableCalendar|accessibleClubIds)\(/',
                $source,
                basename($file).' must resolve its club/calendar through McpContext (club.mcp.access)',
            );
            self::assertStringNotContainsString('ClubRole::', $source, basename($file).' must not check roles itself');
            self::assertStringNotContainsString('->find(Calendar::class', $source, basename($file).' must not look up calendars itself');
        }
    }

    private function enforcesScope(string $controller): bool
    {
        if (!str_contains($controller, '::')) {
            return false;
        }
        [$class, $action] = explode('::', $controller, 2);
        if (!class_exists($class) || !method_exists($class, $action)) {
            return false;
        }
        $method = new \ReflectionMethod($class, $action);

        $attributes = [...$method->getAttributes(), ...$method->getDeclaringClass()->getAttributes()];
        foreach ($attributes as $attribute) {
            if (!str_ends_with($attribute->getName(), 'IsGranted')) {
                continue;
            }
            $value = $attribute->getArguments()[0] ?? $attribute->getArguments()['attribute'] ?? null;
            if (!\is_string($value)) {
                continue;
            }
            if (str_starts_with($value, 'scope:') || \in_array($value, self::SCOPE_ATTRIBUTES, true)) {
                return true;
            }
        }

        $file = $method->getFileName();
        if (false === $file) {
            return false;
        }
        $lines = \array_slice(file($file) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $body = implode('', $lines);
        foreach (self::SOURCE_MARKERS as $marker) {
            if (str_contains($body, $marker)) {
                return true;
            }
        }

        return false;
    }
}
