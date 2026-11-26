<?php

declare(strict_types=1);

namespace Sacco\Http;

use Sacco\Auth\Auth;
use Sacco\Auth\DevAuth;
use Sacco\Auth\Roles;
use Sacco\Config;
use Sacco\Support\LedgerException;

/**
 * Maps METHOD /api/path/{param} to [Controller::class, 'method']. {id} matches digits only.
 *
 * Route options:
 * - 'auth' => false        public route (default: logged in)
 * - 'roles' => [...]       only these roles (a super admin always passes, see Roles::allows)
 * - 'before_password' => true   allowed while the user still has to change their temporary password
 * - 'before_two_step' => true   allowed for an office account that must still turn on two-step login
 * - 'members_only' => true      a member's own money; office accounts (admins, super admin) are refused
 * - 'can' => 'money'       changes in an area: super admins, and admins the super admin allowed (Roles::can)
 * - 'dev' => true          the developer portal: logged in as a developer, not a SACCO user
 *
 * Signed-in POST/PATCH/PUT/DELETE requests must carry the session's X-CSRF-Token header.
 */
final class Router
{
    private array $routes = [];

    public function get(string $path, array $handler, array $options = []): void
    {
        $this->add('GET', $path, $handler, $options);
    }

    public function post(string $path, array $handler, array $options = []): void
    {
        $this->add('POST', $path, $handler, $options);
    }

    public function patch(string $path, array $handler, array $options = []): void
    {
        $this->add('PATCH', $path, $handler, $options);
    }

    public function delete(string $path, array $handler, array $options = []): void
    {
        $this->add('DELETE', $path, $handler, $options);
    }

    private function add(string $method, string $path, array $handler, array $options): void
    {
        // {id} only matches numbers, so /api/members/search never lands on /api/members/{id}
        $regex = '#^' . preg_replace(['#\{id\}#', '#\{([a-z_]+)\}#'], ['(?P<id>\d+)', '(?P<$1>[^/]+)'], $path) . '$#';
        $this->routes[] = compact('method', 'regex', 'handler', 'options');
    }

    public function dispatch(Request $request): never
    {
        // The developer portal can be limited to the developers' own addresses (DEV_ALLOWED_IPS)
        $allowed = array_filter(array_map('trim', explode(',', (string) Config::get('DEV_ALLOWED_IPS', ''))));
        if ($allowed && str_starts_with($request->path, '/api/dev/') && !in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowed, true)) {
            Response::error('Not found', 404);
        }
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }
            $request->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            $this->guard($request, $route['options']);
            [$class, $method] = $route['handler'];
            try {
                (new $class())->$method($request);
            } catch (LedgerException $e) {
                // A money rule said no; the message is written for the person who tried
                Response::error($e->getMessage(), 422);
            } catch (\Throwable $e) {
                error_log('[sacco] ' . $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
                Response::error(Config::isDebug() ? $e->getMessage() : 'Something went wrong. Please try again.', 500);
            }
            Response::ok();
        }
        Response::error($pathMatched ? 'Method not allowed' : 'Not found', $pathMatched ? 405 : 404);
    }

    private function guard(Request $request, array $options): void
    {
        if (($options['auth'] ?? true) === false) {
            return;
        }
        if (!empty($options['dev'])) {
            $this->guardDeveloper($request, $options);
            return;
        }
        $user = Auth::user();
        if (!$user) {
            Response::error('Please log in.', 401);
        }
        if ($request->method !== 'GET' && !hash_equals(Auth::csrfToken(), $request->header('X-CSRF-Token'))) {
            Response::error('Your session has expired. Please refresh the page.', 403, ['code' => 'session_expired']);
        }
        // Reached from the office with the round switch: they proved who they are there, so a
        // member account that still has its temporary password opens anyway (it keeps it for logins)
        if ($user['must_change_password'] && empty($options['before_password']) && empty($_SESSION['office_id'])) {
            Response::error('Please change your temporary password first.', 403, ['code' => 'must_change_password']);
        }
        // Office accounts work only with two-step login on the login the person used
        if (empty($options['before_two_step']) && ($missing = Auth::twoStepMissing($user))) {
            Response::error($missing === 'setup'
                ? 'Office accounts must use two-step login. Turn it on to continue.'
                : 'Office accounts must use two-step login. Switch back to your member account and turn it on there (Profile), then switch again.', 403, ['code' => 'two_step_required']);
        }
        if (isset($options['roles']) && !Roles::allows($user['role'], $options['roles'])) {
            Response::error('You do not have permission to do that.', 403);
        }
        if (isset($options['can']) && !Roles::can($user, $options['can'])) {
            Response::error('Only the super admin can do this. Your account can see everything and download reports; the super admin can let admins do this on the Setup page.', 403);
        }
        // A member's own money: office accounts (admins, super admin) have none of their own
        if (!empty($options['members_only']) && $user['role'] !== Roles::MEMBER) {
            Response::error('This is an office account, which has no savings or loans. Log in with your member account for that.', 403);
        }
    }

    private function guardDeveloper(Request $request, array $options): void
    {
        $developer = DevAuth::user();
        if (!$developer) {
            Response::error('Please log in to the developer portal.', 401);
        }
        if ($request->method !== 'GET' && !hash_equals(Auth::csrfToken(), $request->header('X-CSRF-Token'))) {
            Response::error('Your session has expired. Please refresh the page.', 403, ['code' => 'session_expired']);
        }
        if ($developer['must_change_password'] && empty($options['before_password'])) {
            Response::error('Please change your temporary password first.', 403, ['code' => 'must_change_password']);
        }
    }
}
