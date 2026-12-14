{#
 # Copyright (c) 2026 github.com/mr-manuel
 # All rights reserved.
 #
 # License: BSD 2-Clause
 #}

{% set readme_url = 'https://github.com/mr-manuel/opnsense-plugins-mr-manuel/blob/master/net/dhcrelay-failover/README.md' %}
<div id="dhcrf_readme_notice" class="alert alert-info hidden" role="alert">
    <p>
        <b>{{ lang._('Welcome to DHCRelay Failover.') }}</b>
        {{ lang._('Before you enable it, read the setup guide in the README: the central DHCP server, the relay and the local fallback server need some preparation.') }}
    </p>
    <p style="margin-top: 0.5em;">
        <a class="btn btn-default btn-sm" href="{{ readme_url }}#setup-guide" target="_blank" rel="noopener noreferrer">
            <i class="fa fa-book fa-fw"></i> {{ lang._('Open the README') }}</a>
        <button class="btn btn-primary btn-sm" id="dhcrf_readme_ack" type="button">
            <i class="fa fa-check fa-fw"></i> {{ lang._('I have read the README, do not show this again') }}</button>
    </p>
</div>

<div class="content-box __mb" style="padding: 1em;">
    <a class="pull-right" href="{{ readme_url }}" target="_blank" rel="noopener noreferrer">
        <i class="fa fa-question-circle fa-fw"></i> {{ lang._('Help: README on GitHub') }}</a>
    <h2 style="margin-top: 0;">{{ lang._('Status') }}</h2>
    <div id="dhcrf_daemon_warning" class="alert alert-warning hidden" role="alert"></div>
    <div id="dhcrf_problems" class="alert alert-danger hidden" role="alert"></div>
    <table class="table table-condensed table-striped" id="dhcrf_status">
        <thead>
            <tr>
                <th>{{ lang._('Interface') }}</th>
                <th>{{ lang._('Mode') }}</th>
                <th>{{ lang._('Relay') }}</th>
                <th>{{ lang._('Fallback server (on this interface)') }}</th>
                <th>{{ lang._('Last check') }}</th>
                <th>{{ lang._('Failures / stable since') }}</th>
                <th>{{ lang._('Last switch') }}</th>
                <th>{{ lang._('Control') }}</th>
            </tr>
        </thead>
        <tbody></tbody>
    </table>
    <h3>{{ lang._('Networks and address ranges') }}</h3>
    <table class="table table-condensed table-striped" id="dhcrf_ranges">
        <thead>
            <tr>
                <th>{{ lang._('Interface') }}</th>
                <th>{{ lang._('Interface network') }}</th>
                <th>{{ lang._('Central DHCP server (relay mode)') }}</th>
                <th>{{ lang._('Fallback pool (local server)') }}</th>
            </tr>
        </thead>
        <tbody></tbody>
    </table>
    <p>
        {{ lang._('Automatic switches (flap protection)') }}: <span id="dhcrf_switches">-</span>
        <button class="btn btn-default btn-xs pull-right" id="dhcrf_probe" type="button">
            <i class="fa fa-stethoscope fa-fw"></i> {{ lang._('Run checks now') }} <i id="dhcrf_probe_progress"></i></button>
    </p>
    <pre id="dhcrf_probe_result" class="hidden" style="margin-top: 1em;"></pre>
</div>

<div class="content-box __mb">
    {{ partial('layout_partials/base_bootgrid_table', formGridMonitor) }}
</div>

<div class="content-box" style="padding-bottom: 1.5em;">
    {{ partial("layout_partials/base_form",['fields':settingsForm,'id':'frm_settings'])}}
    <div class="col-md-12">
        <hr />
        <button class="btn btn-primary" id="saveAct" type="button"><b>{{ lang._('Save') }}</b> <i id="saveAct_progress"></i></button>
        <button class="btn pull-right" id="testmailAct" type="button"><b>{{ lang._('Send test mail') }}</b> <i id="testmailAct_progress"></i></button>
    </div>
</div>

{{ partial('layout_partials/base_dialog',['fields':formDialogMonitor,'id':formGridMonitor['edit_dialog_id'],'label':lang._('Edit monitored relay')]) }}

<script>
    $(function() {
        function fmtTs(ts) {
            return ts ? new Date(ts * 1000).toLocaleString() : '-';
        }

        function esc(text) {
            return $('<div/>').text(text === null || text === undefined ? '' : String(text)).html();
        }

        function svcBadge(enabled, running) {
            var cls = running ? 'label-success' : (enabled ? 'label-danger' : 'label-default');
            var txt = (enabled ? '{{ lang._("enabled") }}' : '{{ lang._("disabled") }}') + ', ' +
                (running ? '{{ lang._("running") }}' : '{{ lang._("stopped") }}');
            return '<span class="label ' + cls + '">' + txt + '</span>';
        }

        var fallbackNames = {'kea': 'Kea', 'dnsmasq': 'Dnsmasq'};
        var overrideButtons = [
            ['relay', 'fa-random', '{{ lang._("Force relay") }}'],
            ['fallback', 'fa-server', '{{ lang._("Force local DHCP (fallback)") }}'],
            ['auto', 'fa-magic', '{{ lang._("Automatic") }}']
        ];

        function refreshState() {
            ajaxGet('/api/dhcrelayfailover/service/state', {}, function(data) {
                var $body = $('#dhcrf_status tbody').empty();
                var $ranges = $('#dhcrf_ranges tbody').empty();
                if (!data || data.error || !data.channels) {
                    $body.append('<tr><td colspan="8">' + esc(data && data.error ? data.error : 'no data') + '</td></tr>');
                    return;
                }
                $('#dhcrf_daemon_warning').toggleClass('hidden', data.daemon_running)
                    .text('{{ lang._("The failover daemon is not running. Enable the plugin and save to start it; nothing is switched automatically meanwhile.") }}');
                $('#dhcrf_problems').toggleClass('hidden', !(data.problems && data.problems.length))
                    .html($.map(data.problems || [], esc).join('<br/>'));
                $('#dhcrf_switches').text(data.switches_in_window + ' / ' +
                    (data.general.max_switches_per_hour > 0 ? data.general.max_switches_per_hour : '{{ lang._("unlimited") }}') +
                    ' {{ lang._("within") }} ' + data.general.flap_window_hours + ' h');
                if (!data.channels.length) {
                    $body.append('<tr><td colspan="8"><i>{{ lang._("No relay monitored yet. Add one below.") }}</i></td></tr>');
                }
                $.each(data.channels, function(i, ch) {
                    var name = esc(ch.interface_descr) + ' <small>(' + esc(ch.interface) + ', ' + esc(ch.family) +
                        (ch.carp ? ', CARP ' + esc(ch.carp) : '') + ')</small>' +
                        (ch.description ? '<br/><small>' + esc(ch.description) + '</small>' : '');

                    var central = esc(ch.destination || '') + ': ' + esc((ch.targets || []).join(', '));
                    var ci = ch.central_info;
                    if (ci) {
                        var parts = [];
                        if (ci.subnet_mask) { parts.push('{{ lang._("mask") }} ' + esc(ci.subnet_mask)); }
                        if (ci.routers) { parts.push('{{ lang._("router") }} ' + esc(ci.routers.join(', '))); }
                        if (ci.dns_servers) { parts.push('DNS ' + esc(ci.dns_servers.join(', '))); }
                        if (ci.domain) { parts.push('{{ lang._("domain") }} ' + esc(ci.domain)); }
                        central += '<br/><small>' + parts.join(' &middot; ') + '<br/>{{ lang._("as answered on") }} ' +
                            fmtTs(ci.time) + '</small>';
                    } else {
                        central += '<br/><small class="text-muted">{{ lang._("Options are shown once the DHCPINFORM probe got an answer. The scope range itself cannot be queried over DHCP.") }}</small>';
                    }
                    var pools = (ch.fallback_pools || []).length ? esc(ch.fallback_pools.join(', ')) :
                        '<span class="text-danger">{{ lang._("no pool for this interface") }}</span>';
                    $ranges.append('<tr><td>' + name + '</td><td>' + esc(ch.subnet || '-') + '</td><td>' + central +
                        '</td><td>' + esc(fallbackNames[ch.fallback] || ch.fallback) + ': ' + pools + '</td></tr>');

                    var modeCls = ch.mode === 'relay' ? 'label-success' : (ch.mode === 'fallback' ? 'label-warning' : 'label-danger');
                    var mode = '<span class="label ' + modeCls + '">' + esc(ch.mode) + '</span>';
                    if (ch.override !== 'auto') {
                        mode += ' <span class="label label-info">{{ lang._("forced") }}</span>';
                    }
                    if (ch.status && ch.status !== 'ok') {
                        mode += '<br/><small>' + esc(ch.status) + '</small>';
                    }
                    if (ch.last_error) {
                        mode += '<br/><small class="text-danger">' + esc(ch.last_error) + '</small>';
                    }
                    var result = ch.last_result === null ? '' :
                        (ch.last_result ? '<i class="fa fa-check text-success"></i> ' : '<i class="fa fa-times text-danger"></i> ') +
                        '<small>' + esc(ch.probe) + ': ' + esc(ch.last_detail) + '</small>';
                    var stab = ch.fails > 0 ? esc(ch.fails) + ' / ' + esc(data.general.failure_threshold) :
                        (ch.ok_since ? '{{ lang._("stable since") }} ' + fmtTs(ch.ok_since) : '-');
                    var buttons = $.map(overrideButtons, function(b) {
                        var active = ch.override === b[0] ? ' active btn-primary' : ' btn-default';
                        return '<button type="button" class="btn btn-xs dhcrf-force' + active + '" data-uuid="' + esc(ch.uuid) +
                            '" data-mode="' + b[0] + '" data-name="' + esc(ch.interface_descr) + '" title="' + b[2] +
                            '" data-toggle="tooltip"><i class="fa ' + b[1] + ' fa-fw"></i></button>';
                    }).join(' ');
                    $body.append(
                        '<tr><td>' + name + '</td>' +
                        '<td>' + mode + '</td>' +
                        '<td>' + svcBadge(ch.relay_enabled, ch.relay_running) + '</td>' +
                        '<td>' + esc(fallbackNames[ch.fallback] || ch.fallback) + ' ' + svcBadge(ch.fallback_enabled, ch.fallback_running) + '</td>' +
                        '<td>' + fmtTs(ch.last_check) + '<br/>' + result + '</td>' +
                        '<td>' + stab + '</td>' +
                        '<td>' + fmtTs(ch.last_switch) + '<br/><small>' + esc(ch.last_switch_reason) + '</small></td>' +
                        '<td style="white-space: nowrap;">' + buttons + '</td></tr>'
                    );
                });
                $('#dhcrf_status [data-toggle="tooltip"]').tooltip({container: 'body'});
            });
        }

        /* show only the mail fields of the selected notification type */
        var notifyFields = {
            'none': [],
            'monit': ['mail_to', 'mail_from'],
            'custom': ['mail_to', 'mail_from', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_verify',
                'smtp_username', 'smtp_password']
        };
        var allMailFields = notifyFields['custom'];
        function updateNotifyFields() {
            var type = $('#dhcrelayfailover\\.general\\.notify').val() || 'none';
            $.each(allMailFields, function(i, f) {
                $('#dhcrelayfailover\\.general\\.' + f).closest('tr').toggle(notifyFields[type].indexOf(f) >= 0);
            });
            $('#testmailAct').toggle(type !== 'none');
        }
        $('#dhcrelayfailover\\.general\\.notify').change(updateNotifyFields);

        ajaxGet('/api/dhcrelayfailover/settings/get', {}, function(data) {
            var ack = data && data.dhcrelayfailover && data.dhcrelayfailover.general ?
                data.dhcrelayfailover.general.readme_ack : '1';
            $('#dhcrf_readme_notice').toggleClass('hidden', ack === '1');
        });
        $('#dhcrf_readme_ack').click(function() {
            ajaxCall('/api/dhcrelayfailover/settings/ack_readme', {}, function() {
                $('#dhcrf_readme_notice').addClass('hidden');
            });
        });

        var data_get_map = {'frm_settings': '/api/dhcrelayfailover/settings/get'};
        mapDataToFormUI(data_get_map).done(function() {
            formatTokenizersUI();
            $('.selectpicker').selectpicker('refresh');
            updateNotifyFields();
        });

        $('#{{ formGridMonitor["table_id"] }}').UIBootgrid({
            search: '/api/dhcrelayfailover/settings/search_monitor',
            get: '/api/dhcrelayfailover/settings/get_monitor/',
            set: '/api/dhcrelayfailover/settings/set_monitor/',
            add: '/api/dhcrelayfailover/settings/add_monitor/',
            del: '/api/dhcrelayfailover/settings/del_monitor/',
            toggle: '/api/dhcrelayfailover/settings/toggle_monitor/'
        });
        $('#{{ formGridMonitor["table_id"] }}').closest('.content-box').find('div.actionBar').parent()
            .prepend($('<td class="col-sm-2 theading-text">{{ lang._("Monitored relays") }}</td>'));

        updateServiceControlUI('dhcrelayfailover');
        refreshState();
        setInterval(refreshState, 5000);

        $('#saveAct').click(function() {
            saveFormToEndpoint('/api/dhcrelayfailover/settings/set', 'frm_settings', function() {
                $('#saveAct_progress').addClass('fa fa-spinner fa-pulse');
                ajaxCall('/api/dhcrelayfailover/service/reconfigure', {}, function() {
                    $('#saveAct_progress').removeClass('fa fa-spinner fa-pulse');
                    updateServiceControlUI('dhcrelayfailover');
                    refreshState();
                });
            }, true);
        });

        $(document).on('click', '.dhcrf-force', function() {
            var uuid = $(this).data('uuid');
            var mode = $(this).data('mode');
            var name = $(this).data('name');
            var text = {
                'relay': '{{ lang._("Stop the local DHCP server on %s and start the relay now? The automatic logic stays off for this interface until you click Automatic.") }}',
                'fallback': '{{ lang._("Stop the relay on %s and let the local DHCP server serve it now? Clients then get short leases from the fallback pool. The automatic logic stays off for this interface until you click Automatic.") }}',
                'auto': '{{ lang._("Return %s to automatic mode? A pending fail-back still waits for the stable time.") }}'
            }[mode].replace('%s', name);
            BootstrapDialog.confirm({
                title: '{{ lang._("DHCRelay Failover") }}',
                message: text,
                type: BootstrapDialog.TYPE_WARNING,
                btnOKLabel: '{{ lang._("Yes") }}',
                callback: function(result) {
                    if (result) {
                        ajaxCall('/api/dhcrelayfailover/service/force/' + uuid + '/' + mode, {}, function(data) {
                            if (data && data.status !== 'ok') {
                                BootstrapDialog.alert({type: BootstrapDialog.TYPE_DANGER, message: esc(data.message)});
                            }
                            refreshState();
                            setTimeout(refreshState, 3000);
                        });
                    }
                }
            });
        });

        $('#dhcrf_probe').click(function() {
            $('#dhcrf_probe_progress').addClass('fa fa-spinner fa-pulse');
            ajaxCall('/api/dhcrelayfailover/service/probe', {}, function(data) {
                $('#dhcrf_probe_progress').removeClass('fa fa-spinner fa-pulse');
                $('#dhcrf_probe_result').removeClass('hidden').text(JSON.stringify(data, null, 2));
            });
        });

        $('#testmailAct').click(function() {
            $('#testmailAct_progress').addClass('fa fa-spinner fa-pulse');
            saveFormToEndpoint('/api/dhcrelayfailover/settings/set', 'frm_settings', function() {
                ajaxCall('/api/dhcrelayfailover/service/testmail', {}, function(data) {
                    $('#testmailAct_progress').removeClass('fa fa-spinner fa-pulse');
                    BootstrapDialog.alert({
                        type: data.status === 'ok' ? BootstrapDialog.TYPE_SUCCESS : BootstrapDialog.TYPE_DANGER,
                        message: esc(data.message)
                    });
                });
            }, true);
        });
    });
</script>
