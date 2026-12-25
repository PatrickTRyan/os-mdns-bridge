<?php

/*
 * Copyright (C) 2026 Pat Ryan
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without
 * modification, are permitted provided that the following conditions are met:
 *
 * 1. Redistributions of source code must retain the above copyright notice,
 *    this list of conditions and the following disclaimer.
 *
 * 2. Redistributions in binary form must reproduce the above copyright
 *    notice, this list of conditions and the following disclaimer in the
 *    documentation and/or other materials provided with the distribution.
 *
 * THIS SOFTWARE IS PROVIDED ``AS IS'' AND ANY EXPRESS OR IMPLIED WARRANTIES,
 * INCLUDING, BUT NOT LIMITED TO, THE IMPLIED WARRANTIES OF MERCHANTABILITY
 * AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED. IN NO EVENT SHALL THE
 * AUTHOR BE LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY,
 * OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF
 * SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS
 * INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN
 * CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
 * ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE
 * POSSIBILITY OF SUCH DAMAGE.
 */

namespace OPNsense\MDNSBridge\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\MDNSBridge\FieldTypes\FilterListField;

/**
 * 1.0.0 -> 1.1.0: "<all>" becomes the "Deny all" mode.
 *
 * Up to 1.0.0 a deny list containing only "<all>" meant "deny everything".
 * 1.1.0 adds a separate query mode per filter, so "deny everything" moved out
 * of the service list into its own mode; the list is then free to name the
 * services a query mode applies to (for example: deny all advertisements
 * from a guest network, but allow its queries for printers).
 *
 * Every filter whose list holds "<all>" gets mode "deny_all" and an empty
 * list. The new query modes default to "same", which generates exactly the
 * mdns-bridge.conf that 1.0.0 generated. Anything removed is logged.
 */
class M1_1_0 extends BaseModelMigration
{
    private function log(string $message): void
    {
        syslog(LOG_WARNING, 'mdns-bridge migration: ' . $message);
    }

    /**
     * @param string $where description for the log
     * @param \OPNsense\Base\FieldTypes\BaseField $mode
     * @param \OPNsense\Base\FieldTypes\BaseField $presets
     * @param \OPNsense\Base\FieldTypes\BaseField $filters
     */
    private function convert(string $where, $mode, $presets, $filters): void
    {
        $values = array_values(array_filter(array_map('trim', explode(',', (string)$filters)), 'strlen'));
        if (!in_array(FilterListField::DENY_ALL, $values, true)) {
            return;
        }
        $others = array_diff($values, [FilterListField::DENY_ALL]);
        $dropped = array_merge(
            array_values(array_filter(array_map('trim', explode(',', (string)$presets)), 'strlen')),
            array_values($others)
        );
        if ((string)$mode !== 'deny' || !empty($dropped)) {
            $this->log(sprintf(
                '%s: "<all>" with mode "%s"%s converted to mode "Deny all"',
                $where,
                (string)$mode,
                empty($dropped) ? '' : ' and other entries (' . implode(', ', $dropped) . ')'
            ));
        }
        $mode->setValue('deny_all');
        $presets->setValue('');
        $filters->setValue('');
    }

    public function run($model)
    {
        parent::run($model);

        foreach ($model->ifaces->iface->iterateItems() as $iface) {
            $name = (string)$iface->interface;
            $this->convert($name . ' inbound', $iface->inbound_mode, $iface->inbound_presets, $iface->inbound_filters);
            $this->convert($name . ' outbound', $iface->outbound_mode, $iface->outbound_presets, $iface->outbound_filters);
        }
        foreach ($model->peers->peer->iterateItems() as $peer) {
            $this->convert(
                sprintf('peer rule %s -> %s', (string)$peer->source, (string)$peer->interface),
                $peer->mode,
                $peer->presets,
                $peer->filters
            );
        }
        /* The global filter could never hold "<all>"; nothing to convert there. */
    }
}
