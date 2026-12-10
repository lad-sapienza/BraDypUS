<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Bdus\Controllers;

use DbAction\ActionError;
use DbAction\Registry;

/**
 * Registration of database functions as actions (bdus_db_actions, M066). Super-admin only:
 * registering a function decides what the application may run in its database.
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
    private function guarded(callable $fn): void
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
            $this->returnJson(['status' => 'error', 'code' => 'error_saved']);
        }
    }
}
