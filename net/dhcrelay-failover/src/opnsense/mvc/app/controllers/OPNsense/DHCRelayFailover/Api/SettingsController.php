<?php

/*
 * Copyright (C) 2026 github.com/mr-manuel
 * All rights reserved.
 *
 * License: BSD 2-Clause
 */

namespace OPNsense\DHCRelayFailover\Api;

use OPNsense\Base\ApiMutableModelControllerBase;
use OPNsense\Core\Config;

class SettingsController extends ApiMutableModelControllerBase
{
    protected static $internalModelClass = '\OPNsense\DHCRelayFailover\General';
    protected static $internalModelName = 'dhcrelayfailover';

    /**
     * remember that the README notice was read, so it is not shown again
     */
    public function ackReadmeAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        Config::getInstance()->lock();
        $mdl = $this->getModel();
        $mdl->general->readme_ack = '1';
        /* skip validation: the notice must go away even with unfinished settings */
        $mdl->serializeToConfig(false, true);
        Config::getInstance()->save();
        return ['status' => 'ok'];
    }

    public function searchMonitorAction()
    {
        return $this->searchBase('monitors.monitor', ['enabled', 'relay', 'probe', 'description'], 'relay');
    }

    public function getMonitorAction($uuid = null)
    {
        return $this->getBase('monitor', 'monitors.monitor', $uuid);
    }

    public function addMonitorAction()
    {
        return $this->addBase('monitor', 'monitors.monitor');
    }

    public function setMonitorAction($uuid)
    {
        return $this->setBase('monitor', 'monitors.monitor', $uuid);
    }

    public function delMonitorAction($uuid)
    {
        return $this->delBase('monitors.monitor', $uuid);
    }

    public function toggleMonitorAction($uuid, $enabled = null)
    {
        return $this->toggleBase('monitors.monitor', $uuid, $enabled);
    }
}
