<?php
/**
 * Magezon
 *
 * This source file is subject to the Magezon Software License, which is available at https://www.magezon.com/license.
 * Do not edit or add to this file if you wish to upgrade the to newer versions in the future.
 * If you wish to customize this module for your needs.
 * Please refer to https://www.magezon.com for more information.
 *
 * @category  Magezon
 * @package   Magezon_Core
 * @copyright Copyright (C) 2019 Magezon (https://www.magezon.com)
 */

namespace Magezon\Core\Controller\Adminhtml\Users;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPutActionInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;

/**
 * Method router for `mgzcore/users/me`, mirroring the WordPress REST resource
 * the client was written against: one path, GET reads and PUT writes.
 *
 * Forwarding keeps the action name as the router resolves it, so `me_detail`
 * lands on `Me\Detail` and `me_update` on `Me\Update`.
 *
 * BOTH method interfaces are required. Magento's HttpMethodValidator rejects a
 * request whenever an action declares any method interface but not the one in
 * hand — declaring only one here would 404 the other verb.
 *
 * This action ALSO accepts the admin form key in the `X-WP-Nonce` header in
 * place of the per-URL secret key. With "Add Secret Key to URLs" on (the
 * Magento default), `_processUrlKeys()` checks every non-POST request against
 * a `/key/<hash>/` path segment the editor's `apiFetch` never builds, so the
 * editor's GET and PUT here answered 302 to the dashboard — the browser then
 * replayed the PUT there and got 404 — and preferences were never stored
 * (measured 2026-10-20, Magento 2.4.9). The header carries the same form key
 * the editor already sends; a custom header cannot be set cross-site without
 * a CORS preflight, so it is not weaker than the URL key it replaces. It is
 * accepted from the header ONLY, never from a `nonce` URL param, and only by
 * this action — the check runs once, on this matched action, before the
 * forward, and every other admin route keeps Magento's per-route key.
 */
class Me extends Action implements HttpGetActionInterface, HttpPutActionInterface
{
    /**
     * Header the editor's nonce middleware puts the admin form key in.
     *
     * Mirrors `Magezon\Editor\Model\Url::SECRET_KEY_HEADER_NAME`; duplicated
     * because Core must not depend on Editor.
     */
    const NONCE_HEADER_NAME = 'X-WP-Nonce';

    /**
     * @var FormKey
     */
    private $formKey;

    /**
     * @param Context $context
     * @param FormKey $formKey
     */
    public function __construct(
        Context $context,
        FormKey $formKey
    ) {
        parent::__construct($context);
        $this->formKey = $formKey;
    }

    /**
     * @return void
     */
    public function execute()
    {
        $request = $this->getRequest();

        // HEAD is mapped to HttpGetActionInterface by the framework, so it passes
        // the method validator and lands here — it must be routed like GET, or a
        // HEAD would answer 404 where the matching GET answers 200.
        if ($request->isGet() || $request->isHead()) {
            $this->_forward('me_detail');
            return;
        }

        if ($request->isPut()) {
            $this->_forward('me_update');
            return;
        }

        // Unreachable today, and the reasons differ per verb — measured against
        // all six on 2026-07-29: DELETE and PATCH are 404'd by HttpMethodValidator
        // before execute() runs (this action declares Get+Put, so any other
        // MAPPED verb is rejected), while POST never reaches the validator at all
        // — the admin CSRF layer 302s a form-key-less POST first. Kept as the
        // honest fallback should the framework ever map a new verb onto one of
        // the two interfaces above.
        $this->_forward('noroute');
    }

    /**
     * Accept the form key from the `X-WP-Nonce` header, else Magento's own check.
     *
     * Only reached when secret keys are on and the request is not a POST
     * (POST is covered by the form-key validator instead). An absent or empty
     * header, or one that does not match, falls through to the parent, so a
     * valid `/key/<hash>/` URL keeps working and nothing else does.
     *
     * @return bool
     */
    protected function _validateSecretKey()
    {
        $nonce = (string) $this->getRequest()->getHeader(self::NONCE_HEADER_NAME);

        if ($nonce !== '' && Security::compareStrings($this->formKey->getFormKey(), $nonce)) {
            return true;
        }

        return parent::_validateSecretKey();
    }
}
