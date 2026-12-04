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
 * @copyright Copyright (C) 2026 Magezon (https://www.magezon.com)
 */

declare(strict_types=1);

namespace Magezon\Core\Test\Unit\Controller\Adminhtml\Users;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magezon\Core\Controller\Adminhtml\Users\Me;
use PHPUnit\Framework\TestCase;

/**
 * `Me::_validateSecretKey()` accepts the form key from the `X-WP-Nonce` header
 * and nothing else new: a missing, empty or wrong header, and a `nonce` URL
 * param, all fall through to Magento's own `/key/<hash>/` check.
 */
class MeTest extends TestCase
{
    private const FORM_KEY = 'AbCdEfGh12345678';

    private const URL_SECRET_KEY = 'url-secret-key-hash';

    /**
     * @param array $headers header name => value, as `Http::getHeader()` answers
     * @param array $params  request param name => value
     * @return bool
     */
    private function validate(array $headers, array $params = []): bool
    {
        $request = $this->createStub(Http::class);
        $request->method('getHeader')->willReturnCallback(
            static function ($name) use ($headers) {
                return $headers[$name] ?? false;
            }
        );
        $request->method('getParam')->willReturnCallback(
            static function ($name, $default = null) use ($params) {
                return $params[$name] ?? $default;
            }
        );
        $request->method('getActionName')->willReturn('me');

        $backendUrl = $this->createStub(UrlInterface::class);
        $backendUrl->method('getSecretKey')->willReturn(self::URL_SECRET_KEY);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getBackendUrl')->willReturn($backendUrl);

        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn(self::FORM_KEY);

        $method = new \ReflectionMethod(Me::class, '_validateSecretKey');

        return $method->invoke(new Me($context, $formKey));
    }

    public function testHeaderMatchingTheFormKeyIsAccepted(): void
    {
        $this->assertTrue($this->validate([Me::NONCE_HEADER_NAME => self::FORM_KEY]));
    }

    public function testWrongHeaderFallsThroughToTheUrlKeyCheck(): void
    {
        $this->assertFalse($this->validate([Me::NONCE_HEADER_NAME => 'AAAAAAAAAAAAAAAA']));

        // Falling through means a valid URL key still passes alongside it.
        $this->assertTrue($this->validate(
            [Me::NONCE_HEADER_NAME => 'AAAAAAAAAAAAAAAA'],
            [UrlInterface::SECRET_KEY_PARAM_NAME => self::URL_SECRET_KEY]
        ));
    }

    public function testEmptyOrMissingHeaderFallsThrough(): void
    {
        $this->assertFalse($this->validate([Me::NONCE_HEADER_NAME => '']));
        $this->assertFalse($this->validate([]));
        $this->assertTrue($this->validate([], [UrlInterface::SECRET_KEY_PARAM_NAME => self::URL_SECRET_KEY]));
    }

    public function testNonceUrlParamIsNotAccepted(): void
    {
        $this->assertFalse($this->validate([], ['nonce' => self::FORM_KEY]));
    }
}
