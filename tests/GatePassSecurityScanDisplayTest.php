<?php

namespace App\Controllers {
    class Security_Controller {
        public $login_user;
        public $request;
        public $response;
    }
}

namespace {
    require_once __DIR__ . '/../app/Libraries/Portal_monitor.php';
    require_once __DIR__ . '/../app/Controllers/Gate_pass_security_inbox.php';
    require_once __DIR__ . '/../app/Libraries/Gate_pass_qr.php';
    require_once __DIR__ . '/../app/Helpers/general_helper.php';
    define('ENVIRONMENT', 'production');
    function config($name) {
        static $app;
        return $app ??= (object)['baseURL' => 'https://port.example.test/permits/', 'indexPage' => 'index.php', 'baseURLFromRequest' => false];
    }
    function service($name) {
        if ($name !== 'throttler') throw new RuntimeException('Unexpected service');
        return new class { public function check($key, $capacity, $seconds) { return true; } };
    }
    function app_lang($key) { return $key; }
    function get_uri($path) { return $path; }
    function esc($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
    function modal_anchor($url, $text, $options = []) { return '<a href="' . $url . '">' . $text . '</a>'; }
    function js_anchor($text, $options = []) { return '<a href="' . ($options['data-action-url'] ?? '') . '">' . $text . '</a>'; }
    function gate_pass_vehicle_plate_display($row) { return 'TEST-PLATE'; }
    function gate_pass_vehicle_mulkiyah_path_value($row) { return ''; }

    $class = new ReflectionClass(\App\Controllers\Gate_pass_security_inbox::class);
    $controller = $class->newInstanceWithoutConstructor();
    $controller->login_user = (object)['id' => 101, 'is_admin' => 0];
    $controller->response = new class {
        public function setJSON($value) { return $value; }
    };
    $requestModel = new class {
        public object $request;
        public function get_details($options) {
            return new class($this->request) {
                public function __construct(private object $row) {}
                public function getRow() { return $this->row; }
            };
        }
    };
    $assignments = new class {
        public function get_user_assignments($id) {
            return new class {
                public function getResult() { return [(object)['company_id' => 11]]; }
            };
        }
    };
    $children = new class {
        public function get_details($options) {
            return new class {
                public function getResult() {
                    return [(object)['id' => 50, 'gate_pass_request_id' => 46, 'full_name' => 'TEST VISITOR',
                        'id_type' => 'TEST', 'id_number' => 'TEST-ID', 'nationality' => 'TEST', 'phone' => '',
                        'role' => 'visitor', 'type' => 'private', 'is_blocked' => 0, 'block_reason' => '']];
                }
            };
        }
    };
    foreach (['Gate_pass_requests_model' => $requestModel, 'Gate_pass_security_users_model' => $assignments,
        'Gate_pass_request_visitors_model' => $children, 'Gate_pass_request_vehicles_model' => $children] as $name => $model) {
        $class->getProperty($name)->setValue($controller, $model);
    }

    $checks = 0;
    $extract = $class->getMethod('_extract_qr_token');
    $token = str_repeat('a', 64);
    foreach ([false, true] as $derived) {
        config('App')->baseURLFromRequest = $derived;
        $printed = \App\Libraries\Gate_pass_qr::passPayload($token);
        $expected = $derived ? $token : 'https://port.example.test/permits/index.php/guest_gate_pass/verify#pass=' . $token;
        if ($printed !== $expected || $extract->invoke($controller, $printed) !== $token) {
            throw new RuntimeException('A printed pass must resolve with either base URL configuration');
        }
        $checks++;
    }
    foreach ([
        ['issued', 'rop_approved', 11, 0, true, false],
        ['issued', 'issued', 11, 0, true, false],
        ['security', 'commercial_approved', 11, 0, true, false],
        ['security', 'rejected', 11, 0, true, false],
        ['security', 'cancelled', 11, 0, true, false],
        ['issued', 'rop_approved', 14, 0, false, false],
        ['security', 'commercial_approved', 14, 0, false, false],
        ['issued', 'cancelled', 11, 0, false, false],
        ['security', 'returned', 11, 0, false, false],
        ['commercial', 'department_approved', 11, 0, false, false],
        ['issued', 'rop_approved', 11, 1, false, false],
    ] as [$stage, $status, $company, $deleted, $canView, $canEdit]) {
        $requestModel->request = (object)['id' => 46, 'stage' => $stage, 'status' => $status,
            'company_id' => $company, 'deleted' => $deleted];
        foreach (['visitors_list_data', 'vehicles_list_data'] as $method) {
            $data = $controller->$method(46)['data'];
            if (count($data) !== ($canView ? 1 : 0)) {
                throw new RuntimeException("Incorrect $method visibility: $stage/$status/company $company/deleted $deleted");
            }
            $checks++;
            if ($canView) {
                $actions = end($data[0]);
                // Blocking remains available at the gate, independently of request editing.
                $hasEdit = str_contains($actions, '/visitor_modal_form') || str_contains($actions, '/vehicle_modal_form');
                $hasDelete = str_contains($actions, '/delete_');
                if ($hasEdit !== $canEdit || $hasDelete !== $canEdit) {
                    throw new RuntimeException("Incorrect $method editing controls: $stage/$status");
                }
                $checks++;
            }
        }
    }
    $review = (object)['stage'=>'security','status'=>'commercial_approved','company_id'=>11,'deleted'=>0];
    foreach (['request_edit_modal_form','save_request_patch','visitor_modal_form','save_visitor','delete_visitor',
        'vehicle_modal_form','save_vehicle','delete_vehicle'] as $action) {
        $method = $class->getMethod($action);
        $lines = file($method->getFileName());
        $body = implode('', array_slice($lines, $method->getStartLine()-1, $method->getEndLine()-$method->getStartLine()+1));
        if (!str_contains($body, '_can_edit_application($request)')) throw new RuntimeException("Missing edit authorization on $action");
        $checks++;
    }
    $edit = $class->getMethod('_can_edit_application');
    $canReview = $class->getMethod('_can_review_request');
    if (!$canReview->invoke($controller,$review) || $edit->invoke($controller,$review)) throw new RuntimeException('Security can review only');
    $requestModel->request = (object)['id'=>46, 'stage'=>'issued', 'status'=>'issued', 'deleted'=>0,
        'company_id'=>11, 'visit_from'=>'2000-01-01', 'visit_to'=>'2099-12-31'];
    $controller->request = new class {
        public function getIPAddress() { return '192.0.2.1'; }
        public function getPost($key) { return str_repeat('a', 64); }
    };
    $passes = new class {
        public function get_by_qr_token($token) {
            return (object)['id'=>1, 'status'=>'active', 'gate_pass_request_id'=>46, 'gate_pass_request_visitor_id'=>99];
        }
    };
    $class->getProperty('Gate_passes_model')->setValue($controller, $passes);
    $missingHolder = $controller->lookup_by_qr();
    if ($missingHolder !== ['success'=>false, 'message'=>'gp_scan_holder_unavailable']) {
        throw new RuntimeException('A pass with a removed holder must be refused before issuing scan authorization');
    }
    $checks++;
    $controller->login_user->is_admin = 1;
    if (!$edit->invoke($controller,$review)) throw new RuntimeException('Admin retains its independent editing authority');
    $checks += 2;
    echo "Gate security scan display: $checks checks passed.\n";
}
