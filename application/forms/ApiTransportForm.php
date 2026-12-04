<?php

// SPDX-FileCopyrightText: 2021 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Icingadb\Forms;

use Icinga\Data\ConfigObject;
use Icinga\Module\Icingadb\Command\Transport\CommandTransport;
use Icinga\Module\Icingadb\Command\Transport\CommandTransportException;
use Icinga\Web\Session;
use ipl\Web\Common\CsrfCounterMeasure;
use ipl\Web\Compat\CompatForm;

class ApiTransportForm extends CompatForm
{
    use CsrfCounterMeasure;

    protected function assemble()
    {
        // TODO: Use a validator to check if a name is not already in use
        $this->addElement('text', 'name', [
            'required'      => true,
            'label'         => t('Transport Name')
        ]);

        $this->addElement('hidden', 'transport', [
            'value' => 'api'
        ]);

        $this->addElement('text', 'host', [
            'required'      => true,
            'id'            => 'api_transport_host',
            'label'         => t('Host'),
            'description'   => t('Hostname or address of the Icinga master')
        ]);

        // TODO: Don't rely only on browser validation
        $this->addElement('number', 'port', [
            'required'          => true,
            'label'             => t('Port'),
            'value'             => 5665,
            'min'               => 1,
            'max'               => 65536
        ]);

        $this->addElement('text', 'username', [
            'required'      => true,
            'label'         => t('API Username'),
            'description'   => t('User to authenticate with using HTTP Basic Auth')
        ]);

        $this->addElement('password', 'password', [
            'required'      => true,
            'autocomplete'  => 'new-password',
            'label'         => t('API Password')
        ]);

        $this->addElement('number', 'timeout', [
            'label'         => t('Timeout'),
            'min'           => 1,
            'placeholder'   => 15,
            'description'   => t('Maximum time in seconds to wait when sending a command (default: 15)')
        ]);

        $this->addElement('checkbox', 'reconnect', [
            'label'             => t('Reconnect'),
            'checkedValue'      => '1',
            'uncheckedValue'    => '0',
            'description'       => t(
                'Whether to reconnect if the API is unavailable (e.g. while Icinga 2 reloads),'
                . ' instead of rejecting the command immediately. Reconnects are attempted until the timeout expires'
            )
        ]);

        $this->addElement('submit', 'btn_submit', [
            'label' => t('Save')
        ]);

        $this->addElement($this->createCsrfCounterMeasure(Session::getSession()->getId()));
    }

    public function validate()
    {
        parent::validate();
        if (! $this->isValid) {
            return $this;
        }

        if ($this->getPopulatedValue('force_creation') === 'y') {
            return $this;
        }

        try {
            CommandTransport::createTransport(new ConfigObject($this->getValues()))->probe();
        } catch (CommandTransportException $e) {
            $this->addMessage(
                sprintf(t('Failed to successfully validate the configuration: %s'), $e->getMessage())
            );

            $forceCheckbox = $this->createElement(
                'checkbox',
                'force_creation',
                [
                    'ignore'        => true,
                    'label'         => t('Force Changes'),
                    'description'   => t('Check this box to enforce changes without connectivity validation')
                ]
            );

            $this->registerElement($forceCheckbox);
            $this->decorate($forceCheckbox);
            $this->prepend($forceCheckbox);

            $this->isValid = false;
        }

        return $this;
    }
}
