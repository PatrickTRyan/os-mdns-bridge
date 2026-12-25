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

namespace OPNsense\MDNSBridge;

use OPNsense\Base\BaseModel;
use OPNsense\Base\Messages\Message;

/**
 * mDNS Bridge model.
 *
 * performValidation() adds the cross-field rules that mdns-bridge enforces
 * when it parses mdns-bridge.conf (config.c and filter.c in mdns-bridge
 * 3.1). The daemon exits on any of these, so they are rejected at save
 * time instead of surfacing as a service that will not start.
 *
 * Rules that depend on other grid entries (a peer rule naming an interface
 * that is no longer bridged) are only checked for entries being saved.
 * The configuration template independently skips anything that would be
 * invalid at render time, so a later change elsewhere cannot produce a
 * file the daemon rejects.
 */
class MDNSBridge extends BaseModel
{
    /**
     * Logical names (lan, opt1, ...) of the enabled bridge interfaces,
     * in configuration order, without duplicates.
     *
     * @return string[]
     */
    public function activeInterfaces(): array
    {
        $result = [];
        foreach ($this->ifaces->iface->iterateItems() as $iface) {
            $name = (string)$iface->interface;
            if ($iface->enabled->isEqual('1') && $name !== '' && !in_array($name, $result, true)) {
                $result[] = $name;
            }
        }
        return $result;
    }

    /**
     * The daemon requires at least two interfaces, so the service only
     * counts as enabled when the switch is on and two entries are enabled.
     * Used by the service controller, plugins.inc.d and the control script
     * so that all three agree. The rc.conf.d template applies the same rule.
     */
    public function isServiceEnabled(): bool
    {
        return $this->general->enabled->isEqual('1') && count($this->activeInterfaces()) >= 2;
    }

    /**
     * @return bool true if any field directly below $node changed
     */
    private function nodeChanged($node): bool
    {
        foreach ($node->iterateItems() as $field) {
            if ($field->isFieldChanged()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a filter uses its service list: the mode (for service records)
     * or the query mode is "allow" or "deny" the listed services. A query
     * mode of "same" follows the mode.
     */
    public static function usesList(string $mode, string $queryMode): bool
    {
        $effectiveQuery = $queryMode === 'same' ? $mode : $queryMode;
        return in_array($mode, ['allow', 'deny'], true) || in_array($effectiveQuery, ['allow', 'deny'], true);
    }

    /**
     * Validate one filter definition: mode (service records), query mode,
     * and the service list (common services + custom filters) they share.
     * The list must be non-empty exactly when one of the two modes uses it,
     * so that what is saved is what gets applied.
     *
     * @param \OPNsense\Base\Messages\Messages $messages
     * @param string $mode none, allow, deny or deny_all
     * @param string $queryMode same, allow, deny, allow_all or deny_all
     * @param \OPNsense\Base\FieldTypes\BaseField $presets
     * @param \OPNsense\Base\FieldTypes\BaseField $filters
     */
    private function validateFilterSet($messages, string $mode, string $queryMode, $presets, $filters): void
    {
        $count = count($presets->getValues()) + count($filters->getValues());
        $uses = self::usesList($mode, $queryMode);

        if ($uses && $count === 0) {
            $messages->appendMessage(new Message(
                gettext('Select at least one common service or enter a custom filter: the selected mode or queries setting applies to the listed services.'),
                $filters->__reference
            ));
        } elseif (!$uses && $count > 0) {
            $messages->appendMessage(new Message(
                gettext('Services are listed, but neither the mode nor the queries setting uses them. Choose a setting that applies to the listed services, or clear the lists.'),
                $filters->__reference
            ));
        }
    }

    public function performValidation($validateFullModel = false)
    {
        $messages = parent::performValidation($validateFullModel);

        /* [global] */
        $general = $this->general;
        if ($validateFullModel || $this->nodeChanged($general)) {
            if ($general->disable_ipv4->isEqual('1') && $general->disable_ipv6->isEqual('1')) {
                $messages->appendMessage(new Message(
                    gettext('IPv4 and IPv6 cannot both be disabled.'),
                    $general->disable_ipv6->__reference
                ));
            }
            $this->validateFilterSet(
                $messages,
                (string)$general->inbound_mode,
                (string)$general->inbound_query_mode,
                $general->inbound_presets,
                $general->inbound_filters
            );
        }

        /* [interface] sections */
        foreach ($this->ifaces->iface->iterateItems() as $iface) {
            if (!$validateFullModel && !$this->nodeChanged($iface)) {
                continue;
            }
            if ($iface->disable_ipv4->isEqual('1') && $iface->disable_ipv6->isEqual('1')) {
                $messages->appendMessage(new Message(
                    gettext('IPv4 and IPv6 cannot both be disabled. Disable this entry instead.'),
                    $iface->disable_ipv6->__reference
                ));
            }
            $this->validateFilterSet(
                $messages,
                (string)$iface->inbound_mode,
                (string)$iface->inbound_query_mode,
                $iface->inbound_presets,
                $iface->inbound_filters
            );
            $this->validateFilterSet(
                $messages,
                (string)$iface->outbound_mode,
                (string)$iface->outbound_query_mode,
                $iface->outbound_presets,
                $iface->outbound_filters
            );
        }

        /* peer-specific outbound filters */
        $active = $this->activeInterfaces();
        $pairs = [];
        foreach ($this->peers->peer->iterateItems() as $uuid => $peer) {
            $pair = (string)$peer->interface . '|' . (string)$peer->source;
            $pairs[$pair] = ($pairs[$pair] ?? 0) + 1;
        }
        foreach ($this->peers->peer->iterateItems() as $peer) {
            if (!$validateFullModel && !$this->nodeChanged($peer)) {
                continue;
            }
            $interface = (string)$peer->interface;
            $source = (string)$peer->source;
            if ($interface !== '' && $interface === $source) {
                $messages->appendMessage(new Message(
                    gettext('The source interface must differ from the outbound interface.'),
                    $peer->source->__reference
                ));
            }
            if ($interface !== '' && !in_array($interface, $active, true)) {
                $messages->appendMessage(new Message(
                    gettext('This interface is not an enabled bridge interface. Add or enable it on the Interfaces tab first.'),
                    $peer->interface->__reference
                ));
            }
            if ($source !== '' && !in_array($source, $active, true)) {
                $messages->appendMessage(new Message(
                    gettext('This interface is not an enabled bridge interface. Add or enable it on the Interfaces tab first.'),
                    $peer->source->__reference
                ));
            }
            if (($pairs[$interface . '|' . $source] ?? 0) > 1) {
                $messages->appendMessage(new Message(
                    gettext('A rule for this interface and source already exists. mdns-bridge allows one list per pair.'),
                    $peer->source->__reference
                ));
            }
            $this->validateFilterSet(
                $messages,
                (string)$peer->mode,
                (string)$peer->query_mode,
                $peer->presets,
                $peer->filters
            );
        }

        return $messages;
    }
}
