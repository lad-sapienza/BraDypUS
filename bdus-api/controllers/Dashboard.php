<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Bdus\Controllers;

use Dashboard\BlockError;
use Dashboard\Blocks;

/**
 * The home page: GET /api/dashboard (composed list, no data), one request per block for the data,
 * and the editing endpoints. Who may edit what, and the limits, are decided in Dashboard\Blocks.
 * See bdus-docs/dev/dashboard-plan.md.
 */
class Dashboard extends \Bdus\Controller
{
    /** GET — { status, defaults, blocks: [ {id, scope, owner_id, type, config, lock_mode, editable, slow} ], hidden, order, limits } */
    public function getDashboard(): void
    {
        $this->guarded(fn(): array => ['status' => 'success'] + $this->blocks()->compose());
    }

    /** GET ?scope=project|group|user&owner_id= — the blocks of one scope, for the editor */
    public function listBlocks(): void
    {
        $scope = (string) ($this->get['scope'] ?? 'user');
        $owner = isset($this->get['owner_id']) ? (int) $this->get['owner_id'] : null;
        $this->guarded(fn(): array => ['status' => 'success', 'blocks' => $this->blocks()->listScope($scope, $owner)]);
    }

    /** GET — evaluates one block with the viewer's permissions: { status, available, … } */
    public function getBlockData(): void
    {
        $id = (int) ($this->request['id'] ?? 0);
        $this->guarded(fn(): array => ['status' => 'success'] + $this->blocks()->data($id));
    }

    /** POST — turns the generated default dashboard into editable rows (admin) */
    public function materialise(): void
    {
        $this->guarded(function (): array {
            $this->blocks()->materialise();
            return ['status' => 'success', 'code' => 'ok_save'];
        });
    }

    /** POST { scope, owner_id?, type, config, lock_mode? } */
    public function createBlock(): void
    {
        $this->guarded(fn(): array => [
            'status' => 'success',
            'code'   => 'ok_save',
            'block'  => $this->blocks()->create(
                (string) ($this->post['scope'] ?? ''),
                isset($this->post['owner_id']) ? (int) $this->post['owner_id'] : null,
                (string) ($this->post['type'] ?? ''),
                $this->post['config'] ?? [],
                $this->post['lock_mode'] ?? null
            ),
        ]);
    }

    /** PUT { config, lock_mode? } — the type and the scope of a block never change */
    public function updateBlock(): void
    {
        $id = (int) ($this->request['id'] ?? 0);
        $this->guarded(function () use ($id): array {
            $block = $this->blocks()->update($id, $this->post['config'] ?? [], $this->post['lock_mode'] ?? null);
            return $block === null
                ? ['status' => 'error', 'code' => 'block_not_found']
                : ['status' => 'success', 'code' => 'ok_save', 'block' => $block];
        });
    }

    public function deleteBlock(): void
    {
        $id = (int) ($this->request['id'] ?? 0);
        $this->guarded(fn(): array => $this->blocks()->delete($id)
            ? ['status' => 'success', 'code' => 'ok_erase']
            : ['status' => 'error', 'code' => 'block_not_found']);
    }

    /** PUT { scope, owner_id?, ids: [ … ] } — the listed blocks of the scope come first, in that order */
    public function reorder(): void
    {
        $ids = $this->post['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids)) {
            $this->returnJson(['status' => 'error', 'code' => 'parameter_missing', 'detail' => 'ids']);
            return;
        }
        $this->guarded(function () use ($ids): array {
            $this->blocks()->reorder(
                (string) ($this->post['scope'] ?? ''),
                isset($this->post['owner_id']) ? (int) $this->post['owner_id'] : null,
                $ids
            );
            return ['status' => 'success', 'code' => 'ok_save'];
        });
    }

    /** PUT { hidden: [ids], order: [ids] } — the user's own choices about the blocks they see */
    public function saveMine(): void
    {
        $this->guarded(fn(): array => ['status' => 'success', 'code' => 'ok_save']
            + $this->blocks()->saveOverride(
                is_array($this->post['hidden'] ?? null) ? $this->post['hidden'] : [],
                is_array($this->post['order'] ?? null) ? $this->post['order'] : []
            ));
    }

    private function blocks(): Blocks
    {
        return new Blocks($this->db, $this->cfg, $this->access());
    }

    private function guarded(callable $fn): void
    {
        if (!\Auth\Authorization::can('enter')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }
        try {
            $this->returnJson($fn());
        } catch (BlockError $e) {
            $this->returnJson(array_filter(
                ['status' => 'error', 'code' => $e->errorCode, 'detail' => $e->detail],
                fn($v) => $v !== null
            ));
        } catch (\Throwable $e) {
            $this->log?->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'generic_error']);
        }
    }
}
