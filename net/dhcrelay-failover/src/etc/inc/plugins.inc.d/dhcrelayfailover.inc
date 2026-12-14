<?php

/*
 * Copyright (C) 2026 github.com/mr-manuel
 * All rights reserved.
 *
 * License: BSD 2-Clause
 */

function dhcrelayfailover_services()
{
    $services = [];

    if ((string)(new \OPNsense\DHCRelayFailover\General())->general->enabled == '1') {
        $services[] = [
            'description' => gettext('DHCRelay Failover'),
            'configd' => [
                'restart' => ['dhcrelayfailover restart'],
                'start' => ['dhcrelayfailover start'],
                'stop' => ['dhcrelayfailover stop'],
            ],
            'name' => 'dhcrelayfailover',
            'pidfile' => '/var/run/dhcrelayfailover.pid',
        ];
    }

    return $services;
}

function dhcrelayfailover_syslog()
{
    return [
        'dhcrelayfailover' => ['facility' => ['dhcrelayfailover']],
    ];
}
