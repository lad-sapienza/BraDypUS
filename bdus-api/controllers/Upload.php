<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Bdus\Controllers;

use Upload\Temp;
use Upload\UploadException;

/** Files too large for one request, received in pieces and then used by an import. */
class Upload extends \Bdus\Controller
{
    /**
     * POST /api/upload — multipart: chunk=<binary>, index=<0…>, upload_id (after the first chunk).
     * Response: { status, code, upload_id }
     */
    public function chunk(): void
    {
        if (!\Auth\Authorization::canOnSomeTable('edit') && !\Auth\Authorization::canOnSomeTable('add_new')) {
            $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
            return;
        }

        $chunk = $_FILES['chunk'] ?? null;
        if (!$chunk || $chunk['error'] !== UPLOAD_ERR_OK) {
            $this->returnJson(['status' => 'error', 'code' => 'upload_failed']);
            return;
        }

        try {
            $id = Temp::forCurrentUser()->addChunk(
                ($this->post['upload_id'] ?? '') ?: null,
                (int) ($this->post['index'] ?? 0),
                $chunk['tmp_name']
            );
            $this->returnJson(['status' => 'success', 'code' => 'ok', 'upload_id' => $id]);
        } catch (UploadException $e) {
            $this->returnJson(['status' => 'error', 'code' => $e->getMessage()]);
        }
    }
}
