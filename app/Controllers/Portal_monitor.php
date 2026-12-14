<?php

namespace App\Controllers;

use App\Libraries\Portal_monitor as Monitor;

final class Portal_monitor extends Security_Controller
{
    public function index()
    {
        $this->access_only_admin();
        return $this->response->setHeader('Cache-Control', 'private, no-store')
            ->setBody(view('portal_monitor', Monitor::summary()));
    }
}
