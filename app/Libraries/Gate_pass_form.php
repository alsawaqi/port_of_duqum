<?php

namespace App\Libraries;

use Config\Services;

final class Gate_pass_form
{
    public const LABELS = [
        'first_name' => 'first_name', 'last_name' => 'last_name', 'email' => 'email',
        'phone_local' => 'gate_pass_phone_number', 'phone_country_code' => 'gate_pass_phone_number',
        'emergency_local' => 'gate_pass_emergency_number', 'emergency_country_code' => 'gate_pass_emergency_number',
        'otp_channel' => 'gate_pass_otp_channel', 'password' => 'password', 'password_confirm' => 'password_confirm',
        'captcha_answer' => 'gate_pass_verification', 'id' => 'gate_pass', 'gate_pass_request_id' => 'gate_pass',
        'company_id' => 'company', 'department_id' => 'department', 'gate_pass_purpose_id' => 'purpose',
        'visit_from' => 'visit_from', 'visit_to' => 'visit_to', 'full_name' => 'full_name', 'id_type' => 'id_type',
        'id_number' => 'id_number', 'nationality' => 'nationality', 'phone' => 'phone',
        'visitor_company' => 'gate_pass_visitor_company', 'role' => 'role',
        'plate_prefix' => 'gate_pass_plate_prefix', 'plate_digits' => 'gate_pass_plate_numbers',
        'plate_country' => 'gate_pass_plate_country', 'international_plate_no' => 'gate_pass_international_plate_text',
        'id_attachment_path' => 'gate_pass_id_attachment', 'visa_attachment_path' => 'gate_pass_visa_attachment',
        'photo_attachment_path' => 'gate_pass_photo_attachment', 'driving_license_attachment_path' => 'driving_license_attachment',
        'mulkiyah_attachment_path' => 'gate_pass_mulkiyah_attachment',
    ];

    public static function errors(array $post, array $rules): array
    {
        $validator = Services::validation(null, false);
        if ($validator->setRules($rules)->run($post)) {
            return [];
        }
        $errors = [];
        foreach (array_keys($validator->getErrors()) as $field) {
            $label = app_lang(self::LABELS[$field]);
            $value = $post[$field] ?? '';
            if (is_string($value) && trim($value) === '') {
                $errors[$field] = sprintf(app_lang('gp_field_required'), $label);
            } elseif (in_array($field, ['phone_local', 'emergency_local'], true)) {
                $errors[$field] = sprintf(app_lang('gp_registration_phone_format'), $label);
            } else {
                $errors[$field] = sprintf(app_lang('gp_field_invalid'), $label);
            }
        }
        return $errors;
    }

    public static function failure(array $errors): array
    {
        return ['success' => false, 'message' => implode(' ', $errors), 'errors' => $errors];
    }
}
