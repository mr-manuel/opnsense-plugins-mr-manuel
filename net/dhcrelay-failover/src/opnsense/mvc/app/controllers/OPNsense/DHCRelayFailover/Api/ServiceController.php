<?php

/*
 * Copyright (C) 2026 github.com/mr-manuel
 * All rights reserved.
 *
 * License: BSD 2-Clause
 */

namespace OPNsense\DHCRelayFailover\Api;

use OPNsense\Base\ApiMutableServiceControllerBase;
use OPNsense\Core\Backend;

class ServiceController extends ApiMutableServiceControllerBase
{
    protected static $internalServiceClass = '\OPNsense\DHCRelayFailover\General';
    protected static $internalServiceTemplate = 'OPNsense/DHCRelayFailover';
    protected static $internalServiceEnabled = 'general.enabled';
    protected static $internalServiceName = 'dhcrelayfailover';

    /* settings are re-read by the daemon on every cycle, a restart picks up enable/disable */
    protected function reconfigureForceRestart()
    {
        return 1;
    }

    /**
     * current mode, probe results and switch history
     */
    public function stateAction()
    {
        $response = (new Backend())->configdRun('dhcrelayfailover state');
        $data = json_decode((string)$response, true);
        return is_array($data) ? $data : ['error' => trim((string)$response)];
    }

    /**
     * set the override of one relay: relay, fallback or auto
     */
    public function forceAction($uuid = null, $mode = null)
    {
        if (
            !$this->request->isPost() || !preg_match('/^[0-9a-f-]{36}$/', (string)$uuid) ||
            !in_array($mode, ['relay', 'fallback', 'auto'], true)
        ) {
            return ['status' => 'failed', 'message' => 'invalid request'];
        }
        $response = (new Backend())->configdpRun('dhcrelayfailover force', [$uuid, $mode]);
        $data = json_decode((string)$response, true);
        return is_array($data) ? $data : ['status' => 'failed', 'message' => trim((string)$response)];
    }

    /**
     * run the configured probes once
     */
    public function probeAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $response = (new Backend())->configdRun('dhcrelayfailover probe');
        $data = json_decode((string)$response, true);
        return is_array($data) ? $data : ['error' => trim((string)$response)];
    }

    /**
     * send a test mail with the saved settings
     */
    public function testmailAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $response = (new Backend())->configdRun('dhcrelayfailover testmail');
        $data = json_decode((string)$response, true);
        return is_array($data) ? $data : ['status' => 'failed', 'message' => trim((string)$response)];
    }
}
