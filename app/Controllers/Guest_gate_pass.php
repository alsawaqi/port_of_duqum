<?php

namespace App\Controllers;

use App\Libraries\Portal_monitor;

use App\Libraries\ReCAPTCHA;
use App\Libraries\Gate_pass_captcha;
use App\Libraries\Gate_pass_form;

class Guest_gate_pass extends App_Controller
{
    protected $db;

    function __construct()
    {
        parent::__construct();
        $this->db = db_connect();
    }

    function index()
    {
        // ✅ Public page (no login required)
        // Use the public layout (no sidebar) like Guest_vendor/Request_estimate.
        $view_data = [];
        $view_data["topbar"] = "includes/public/registration_topbar";
        $view_data["left_menu"] = false;
        $view_data["intl_dial_codes"] = require APPPATH . "Config/intl_phone_dial_codes.php";
        $view_data['registration_captcha'] = (new ReCAPTCHA())->registrationData('gate_pass');
        $this->response->setHeader('Cache-Control', 'private, no-store');
        return $this->template->rander("guest_gate_pass/index", $view_data);
    }

    public function captcha_refresh()
    {
        if (strtolower($this->request->getMethod()) !== 'post' || (new ReCAPTCHA())->registrationMode() !== 'local') {
            return $this->response->setStatusCode(404);
        }
        if (!service('throttler')->check('gp_captcha_' . hash('sha256', $this->request->getIPAddress()), 30, 60)) {
            Portal_monitor::record('captcha.refresh_throttled');
            return $this->response->setStatusCode(429)->setJSON(['message' => app_lang('gp_verification_busy')]);
        }
        $purpose = $this->request->getPost('purpose') ?? 'gate_pass';
        if (!in_array($purpose, ['gate_pass', 'vendor', 'signin'], true)) {
            return $this->response->setStatusCode(400);
        }
        return $this->response->setHeader('Cache-Control', 'private, no-store')->setJSON((new Gate_pass_captcha())->issue($purpose));
    }

    public function captcha_audio($id = '')
    {
        $wav = (new Gate_pass_captcha())->audio((string)$id);
        if ($wav === null) {
            Portal_monitor::record('captcha.audio_unavailable');
            return $this->response->setStatusCode(404);
        }
        return $this->response->setHeader('Cache-Control', 'private, no-store')->setContentType('audio/wav')->setBody($wav);
    }

    public function verify()
    {
        return $this->response->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Referrer-Policy', 'no-referrer')->setHeader('X-Robots-Tag', 'noindex')
            ->setBody(view('guest_gate_pass/verify'));
    }

    function save()
    {
        // Create a new identity, or add requester access after verifying its current password.
        Portal_monitor::record('gate_pass.attempt');
        $post = $this->request->getPost();
        $errors = Gate_pass_form::errors($post, [
            "first_name" => "required|string",
            "last_name" => "permit_empty|string",
            "email" => "required|valid_email",
            "phone_country_code" => "required|max_length[12]",
            "phone_local" => "required|regex_match[/^\d{4,15}$/]",
            "emergency_country_code" => "permit_empty|max_length[12]",
            "emergency_local" => "permit_empty|regex_match[/^\d{4,15}$/]",
            "otp_channel" => "required|in_list[email,phone]",
            "password" => "required|string",
            "password_confirm" => "permit_empty|string"
        ]);

        $phoneDial = $this->_normalize_dial_code(is_string($post["phone_country_code"] ?? null) ? $post["phone_country_code"] : '');
        $emergencyDigits = is_string($post["emergency_local"] ?? null) ? trim($post["emergency_local"]) : '';
        $emergencyDial = $this->_normalize_dial_code(is_string($post["emergency_country_code"] ?? null) ? $post["emergency_country_code"] : '');
        if (!$this->_is_allowed_dial($phoneDial)) {
            $errors["phone_country_code"] = sprintf(app_lang("gp_choose_phone_code"), app_lang("gate_pass_phone_number"));
        }
        if ($emergencyDigits !== "" && !$this->_is_allowed_dial($emergencyDial)) {
            $errors["emergency_country_code"] = sprintf(app_lang("gp_choose_phone_code"), app_lang("gate_pass_emergency_number"));
        }
        if ($errors) {
            Portal_monitor::record('gate_pass.validation');
            echo json_encode(Gate_pass_form::failure($errors));
            return;
        }

        if (!service('throttler')->check('gp_register_' . hash('sha256', $this->request->getIPAddress()), 30, 60)) {
            Portal_monitor::record('gate_pass.throttled');
            echo json_encode(['success' => false, 'message' => app_lang('gp_verification_busy')]);
            return;
        }
        $failure = (new ReCAPTCHA())->registrationFailure('gate_pass', $post);
        if ($failure !== null) {
            echo json_encode($failure);
            return;
        }

        $users_table = $this->db->prefixTable("users");
        $gp_users_table = $this->db->prefixTable("gate_pass_users");
        $email = strtolower(trim($post["email"]));
        $password = (string)$post["password"];
        $password_confirm = (string)($post["password_confirm"] ?? "");
        $phone = $this->_merge_e164($phoneDial, $post["phone_local"]);
        $emergencyNumber = $emergencyDigits === "" ? "" : $this->_merge_e164($emergencyDial, $emergencyDigits);

        $local = preg_replace('/[^A-Za-z0-9]/', '', strstr($email, "@", true) ?: "");
        if ($local === "") {
            $local = "gatepass";
        }
        $base = substr($local, 0, 40);
        $username = $base;
        $suffix = 0;
        while (true) {
            $try = $suffix === 0 ? $username : ($base . $suffix);
            $taken = $this->db->query(
                "SELECT id FROM $gp_users_table WHERE username=? LIMIT 1",
                [$try]
            )->getRow();
            if (!$taken) {
                $username = $try;
                break;
            }
            $suffix++;
            if ($suffix > 9999) {
                Portal_monitor::record('gate_pass.save_failed');
                echo json_encode(["success" => false, "message" => app_lang("gate_pass_username_allocate_failed")]);
                return;
            }
        }
        $otp_channel = $this->request->getPost("otp_channel");

        // Guest default portal status (matches Gate_pass_visitors statuses)
        // - active: user can login + access gate pass portal immediately
        // - pending: requester access awaits activation
        // - suspended: user can't login
        $portal_status = "active";

        $existing_user = $this->db->query(
            "SELECT id FROM $users_table WHERE LOWER(TRIM(email))=? LIMIT 1",
            [$email]
        )->getRow();

        if (!$existing_user && $password_confirm === "") {
            Portal_monitor::record('gate_pass.validation');
            echo json_encode([
                "success" => false,
                "message" => app_lang("password_confirm_required"),
                "errors" => ["password_confirm" => app_lang("password_confirm_required")]
            ]);
            return;
        }

        if ($password_confirm !== "" && $password !== $password_confirm) {
            Portal_monitor::record('gate_pass.validation');
            echo json_encode([
                "success" => false,
                "message" => app_lang("passwords_do_not_match"),
                "errors" => ["password_confirm" => app_lang("passwords_do_not_match")]
            ]);
            return;
        }

        $policyErrors = $existing_user ? [] : $this->Users_model->password_policy_errors($password);
        if ($policyErrors) {
            $message = implode(" ", $policyErrors);
            Portal_monitor::record('gate_pass.validation');
            echo json_encode([
                "success" => false,
                "message" => esc($message),
                "errors" => ["password" => esc($message)],
            ]);
            return;
        }

        $this->db->transBegin();

        try {
            // Lock the shared identity before linking; never overwrite its profile,
            // phone (used for OTP), privileges, password, or login status.
            $matches = $this->db->query(
                "SELECT * FROM $users_table WHERE LOWER(TRIM(email))=? FOR UPDATE",
                [$email]
            )->getResult();
            if (count($matches) > 1 || ($existing_user && !$matches)) {
                throw new \DomainException("gate_pass_registration_auth_help");
            }
            if ($matches) {
                $existing_user = $matches[0];
                if ((int)$existing_user->deleted !== 0
                    || (string)$existing_user->status !== "active"
                    || (int)$existing_user->disable_login !== 0
                    || (string)$existing_user->user_type !== "staff"
                ) {
                    throw new \DomainException("gate_pass_registration_auth_help");
                }
                $user_id = (int)$existing_user->id;
                $memberships = $this->db->query(
                    "SELECT * FROM $gp_users_table WHERE user_id=? FOR UPDATE", [$user_id]
                )->getResult();
                if (count($memberships) > 1 || ($memberships
                    && ((int)$memberships[0]->deleted !== 0 || $memberships[0]->status !== "active"))) {
                    // Public signup cannot revive a suspended, pending, invited, or removed membership.
                    throw new \DomainException("gate_pass_registration_auth_help");
                }
                if (!$this->Users_model->verify_user_password($user_id, $password)) {
                    throw new \DomainException("gate_pass_registration_auth_help");
                }
            } else {
                $user_data = [
                    "first_name" => $this->request->getPost("first_name"),
                    "last_name"  => $this->request->getPost("last_name"),
                    "email"      => $email,
                    "password"   => password_hash($password, PASSWORD_DEFAULT),
                    "phone" => $phone,
                    "alternative_phone" => $emergencyNumber,
                    "job_title" => "Gate Pass Visitor",
                    // Legacy schema compatibility; Security_Controller treats a
                    // role-less requester pivot as a portal-only identity.
                    "user_type" => "staff",
                    "is_admin"  => 0,
                    "role_id"   => 0,
                    "status" => "active",
                    "disable_login" => 0,
                    "language" => "",
                    "deleted" => 0
                ];

                $ok = $this->db->table("users")->insert(clean_data($user_data));
                if (!$ok) {
                    throw new \RuntimeException("Unable to create the gate-pass identity.");
                }
                $user_id = (int)$this->db->insertID();
            }

            $existing_pivot_by_user = $this->db->query(
                "SELECT id, username FROM $gp_users_table WHERE user_id=? LIMIT 1",
                [$user_id]
            )->getRow();

            $existing_pivot_by_username = $this->db->query(
                "SELECT id, user_id FROM $gp_users_table WHERE username=? LIMIT 1",
                [$username]
            )->getRow();

            if (!$existing_pivot_by_user && $existing_pivot_by_username) {
                $this->db->transRollback();
                Portal_monitor::record('gate_pass.duplicate');
                echo json_encode([
                    "success" => false,
                    "message" => app_lang("gate_pass_username_exists"),
                    "errors" => ["username" => app_lang("gate_pass_username_exists")]
                ]);
                return;
            }

            if ($existing_pivot_by_user) {
                // Already active: leave the existing username and preferences unchanged.
                $ok = true;
            } else {
                // Insert pivot (gate_pass_users)
                $pivot = [
                    "user_id"     => (int)$user_id,
                    "username"    => $username,
                    "otp_channel" => $otp_channel,
                    "invited_by"  => 0,
                    "status"      => $portal_status,
                    "deleted"     => 0
                ];

                $ok = $this->db->table("gate_pass_users")->insert(clean_data($pivot));
                if (!$ok) {
                    $err = $this->db->error();
                    throw new \RuntimeException("Pivot insert error: " . ($err["message"] ?: "unknown"));
                }
            }

            if ($this->db->transStatus() === false) {
                $err = $this->db->error();
                throw new \RuntimeException("Transaction failed: " . ($err["message"] ?: "unknown"));
            }
            $committed = $this->db->transCommit();
            Portal_monitor::record($committed ? 'gate_pass.saved' : 'gate_pass.save_failed');

            echo json_encode([
                "success" => true,
                "message" => app_lang("gate_pass_account_linked_successfully")
            ]);
        } catch (\DomainException $e) {
            $this->db->transRollback();
            $message = app_lang("gate_pass_registration_auth_help");
            Portal_monitor::record('gate_pass.identity');
            echo json_encode(["success" => false, "message" => $message,
                "errors" => ["password" => $message]]);
        } catch (\Throwable $e) {
            $this->db->transRollback();
            Portal_monitor::record('gate_pass.save_failed');
            log_message("error", "Guest gate-pass registration failed: {class}", [
                "class" => get_class($e),
            ]);
            echo json_encode(["success" => false, "message" => app_lang("error_occurred")]);
        }
    }

    /** @var list<string>|null */
    private static $allowedDialCache = null;

    private function _dial_code_whitelist(): array
    {
        if (self::$allowedDialCache === null) {
            $list = require APPPATH . "Config/intl_phone_dial_codes.php";
            self::$allowedDialCache = array_values(array_unique(array_column($list, "code")));
        }

        return self::$allowedDialCache;
    }

    private function _normalize_dial_code(?string $dial): string
    {
        $dial = trim((string) $dial);
        if ($dial === "") {
            return "";
        }
        if ($dial[0] !== "+") {
            $dial = "+" . ltrim($dial, "+");
        }

        return $dial;
    }

    private function _is_allowed_dial(string $dial): bool
    {
        return in_array($dial, $this->_dial_code_whitelist(), true);
    }

    private function _merge_e164(string $dial, string $localDigits): string
    {
        $localDigits = preg_replace('/\D+/', "", $localDigits) ?? "";
        if ($dial === "" || $localDigits === "") {
            return "";
        }

        return $dial . $localDigits;
    }
}
