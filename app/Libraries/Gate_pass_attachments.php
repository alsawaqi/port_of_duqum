<?php

namespace App\Libraries;

final class Gate_pass_attachments
{
    private array $newFiles = [];

    public static function extensions(string $field): array
    {
        return $field === 'photo_attachment_path' ? ['jpg', 'jpeg', 'png'] : ['jpg', 'jpeg', 'png', 'pdf'];
    }

    public static function accept(string $field): string
    {
        return '.' . implode(',.', self::extensions($field))
            . ',image/jpeg,image/png' . ($field === 'photo_attachment_path' ? '' : ',application/pdf');
    }

    /** The field map lists the accepted inputs and whether each must be on file. */
    public function store(array $files, array $required, ?object $existing, string $relativeDir): array
    {
        $security = new Upload_security();
        $paths = [];
        $pending = [];
        foreach ($required as $field => $isRequired) {
            $label = app_lang(Gate_pass_form::LABELS[$field]);
            $file = $files[$field] ?? null;
            if ($file === null || ($file instanceof \CodeIgniter\HTTP\Files\UploadedFile && $file->getError() === UPLOAD_ERR_NO_FILE)) {
                $old = $field === 'mulkiyah_attachment_path' && $existing
                    ? gate_pass_vehicle_mulkiyah_path_value($existing) : ($existing->{$field} ?? '');
                if (trim((string)$old) !== '') {
                    $paths[$field] = $old;
                } elseif ($isRequired) {
                    Portal_monitor::record('gate_pass.missing_file');
                    throw new \DomainException(sprintf(app_lang('gp_field_required'), $label));
                }
                continue;
            }
            if (!$file instanceof \CodeIgniter\HTTP\Files\UploadedFile) {
                Portal_monitor::record('gate_pass.incomplete_file');
                throw new \DomainException(sprintf(app_lang('gp_upload_incomplete'), $label));
            }
            if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                || ($file->getError() === UPLOAD_ERR_OK && $file->getSize() > Upload_security::GATE_PASS_MAX_BYTES)) {
                Portal_monitor::record('gate_pass.oversize');
                throw new \DomainException(sprintf(app_lang('gp_upload_too_large'), $label));
            }
            if ($file->getError() !== UPLOAD_ERR_OK) {
                Portal_monitor::record('gate_pass.incomplete_file');
                throw new \DomainException(sprintf(app_lang('gp_upload_incomplete'), $label));
            }
            try {
                $security->validateUploadedFile($file, Upload_security::CONTEXT_GATE_PASS, self::extensions($field));
            } catch (UploadSecurityException $e) {
                Portal_monitor::record('gate_pass.upload_rejected');
                $key = $field === 'photo_attachment_path' ? 'gp_photo_invalid' : 'gp_document_invalid';
                throw new \DomainException(sprintf(app_lang($key), $label), 0, $e);
            }
            $pending[$field] = $file;
        }

        foreach ($pending as $field => $file) {
            try {
                $stored = $security->storeUploadedFile($file, WRITEPATH . 'uploads/' . $relativeDir,
                    Upload_security::CONTEXT_GATE_PASS, $field . '_', self::extensions($field));
            } catch (\Throwable $e) {
                Portal_monitor::record('gate_pass.storage_failed');
                log_message('error', 'Gate Pass attachment storage failed for {field}.', ['field' => $field]);
                throw new \DomainException(sprintf(app_lang('gp_upload_incomplete'), app_lang(Gate_pass_form::LABELS[$field])), 0, $e);
            }
            $this->newFiles[] = $stored['path'];
            $paths[$field] = $relativeDir . $stored['stored_name'];
        }
        return $paths;
    }

    public function discardNewFiles(): void
    {
        foreach ($this->newFiles as $file) {
            if (is_file($file) && !unlink($file)) {
                log_message('error', 'Could not remove an uncommitted Gate Pass attachment.');
            }
        }
        $this->newFiles = [];
    }
}
