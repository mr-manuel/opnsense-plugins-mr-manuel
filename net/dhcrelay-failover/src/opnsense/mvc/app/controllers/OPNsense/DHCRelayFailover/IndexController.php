<?php

/*
 * Copyright (C) 2026 github.com/mr-manuel
 * All rights reserved.
 *
 * License: BSD 2-Clause
 */

namespace OPNsense\DHCRelayFailover;

class IndexController extends \OPNsense\Base\IndexController
{
    public function indexAction()
    {
        $this->view->settingsForm = $this->getForm('settings');
        $this->view->formDialogMonitor = $this->getForm('dialogMonitor');
        $this->view->formGridMonitor = $this->getFormGrid('dialogMonitor');
        $this->view->pick('OPNsense/DHCRelayFailover/index');
    }
}
