<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Bdus\Controllers;

use DbAction\ActionError;
use DbAction\Registry;
use DbAction\Runner;

/**
 * Database functions as actions (bdus_db_actions, M066). Registering is for the super admin: it
 * decides what the application may run in its database. Running is for admins (DbAction\Runner).
 */
class DbActions extends \Bdus\Controller
{
    /** GET — { status, supported, actions: [ … ] } */
    public function listRegistrations(): void
    {
        if (!$this->allowed()) {
            return;
        }
        $this->guarded(function (): array {
            $registry = $this->registry();
            return ['status' => 'success', 'supported' => $registry->supported(), 'actions' => $registry->all()];
        });
    }

    /** GET — { status, supported, functions: [ { name, scope } ] } */
    public function listFunctions(): void
    {
        if (!$this->allowed()) {
            return;
        }
        $this->guarded(function (): array {
            $registry = $this->registry();
            return ['status' => 'success', 'supported' => $registry->supported(), 'functions' => $registry->functions()];
        });
    }

    /** POST { fn, label, tb, scope, description?, min_level?, params?, max_records?, timeout_s?, enabled?, position? } */
    public function createRegistration(): void
    {
        if (!$this->allowed()) {
            return;
        }
        $this->guarded(fn(): array => [
            'status' => 'success',
            'code'   => 'ok_db_action_saved',
            'action' => $this->registry()->create($this->post),
        ]);
    }

    /** PUT — same body as the POST: replaces the definition of {id} */
    public function updateRegistration(): void
    {
        if (!$this->allowed()) {
            return;
        }
        $id = (int) ($this->request['id'] ?? 0);
        $this->guarded(function () use ($id): array {
            $action = $this->registry()->update($id, $this->post);
            return $action === null
                ? ['status' => 'error', 'code' => 'db_action_not_found']
                : ['status' => 'success', 'code' => 'ok_db_action_saved', 'action' => $action];
        });
    }

    public function deleteRegistration(): void
    {
        if (!$this->allowed()) {
            return;
        }
        $id = (int) ($this->request['id'] ?? 0);
        $this->guarded(fn(): array => $this->registry()->delete($id)
            ? ['status' => 'success', 'code' => 'ok_db_action_deleted']
            : ['status' => 'error', 'code' => 'db_action_not_found']);
    }

    /** GET ?tb= — { status, actions: [ … ] } the current user can run on that table */
    public function listAvailable(): void
    {
        $tb = $this->get['tb'] ?? null;
        if (!is_string($tb) || $tb === '') {
            $this->returnJson(['status' => 'error', 'code' => 'parameter_missing', 'detail' => 'tb']);
            return;
        }
        $this->guarded(fn(): array => ['status' => 'success', 'actions' => $this->runner()->available($tb)]);
    }

    /** POST { search } — { status, count, max_records } of group action {action} */
    public function previewAction(): void
    {
        $actionId = (int) ($this->request['action'] ?? 0);
        $this->guarded(
            fn(): array => ['status' => 'success'] + $this->runner()->preview($actionId, $this->post['search'] ?? null),
            'db_action_failed'
        );
    }

    /**
     * POST — runs action {action}: `{ id, params? }` for a record action,
     * `{ search, expected_count, params? }` for a group one.
     */
    public function runAction(): void
    {
        $actionId = (int) ($this->request['action'] ?? 0);
        $params   = $this->post['params'] ?? null;
        $search   = $this->post['search'] ?? null;
        $id       = filter_var($this->post['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($search === null && $id === false) {
            $this->returnJson(['status' => 'error', 'code' => 'parameter_missing', 'detail' => 'id']);
            return;
        }
        $this->guarded(function () use ($actionId, $id, $search, $params): array {
            $result = $search === null
                ? $this->runner()->runOnRecord($actionId, $id, $params)
                : $this->runner()->runOnSelection($actionId, $search, $this->post['expected_count'] ?? null, $params);
            return ['status' => 'success', 'code' => 'ok_db_action_run'] + $result;
        }, 'db_action_failed');
    }

    /** GET ?page=&per_page= — { status, total, rows: [ … ] } who ran what */
    public function listLog(): void
    {
        if (!\Auth\Authorization::can('admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }
        $page    = max(1, (int) ($this->get['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($this->get['per_page'] ?? 30)));
        $this->guarded(fn(): array => ['status' => 'success'] + $this->runner()->history($page, $perPage));
    }

    private function runner(): Runner
    {
        return new Runner($this->db, $this->cfg, $this->registry(), $this->log);
    }

    protected function registry(): Registry
    {
        return new Registry($this->db, $this->cfg);
    }

    private function allowed(): bool
    {
        if (!\Auth\Authorization::can('super_admin')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return false;
        }
        return true;
    }

    /** Runs $fn and answers with its result; a refusal or a database failure becomes an error code. */
    private function guarded(callable $fn, string $failure = 'error_saved'): void
    {
        try {
            $this->returnJson($fn());
        } catch (ActionError $e) {
            $this->returnJson(array_filter(
                ['status' => 'error', 'code' => $e->errorCode, 'detail' => $e->detail],
                fn($v) => $v !== null
            ));
        } catch (\Throwable $e) {
            // typically: M066 has not been applied yet
            $this->log?->error($e);
            $this->returnJson(['status' => 'error', 'code' => $failure]);
        }
    }
}
