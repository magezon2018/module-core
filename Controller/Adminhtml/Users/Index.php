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
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use Magento\User\Model\User;

/**
 * GET `mgzcore/users` (`/wp/v2/users`) — the admins the editor can name: an
 * author's name and avatar on a note, the people a mention can pick.
 * GET `mgzcore/users/index/id/N` (`/wp/v2/users/N`) — one of them.
 *
 * Active admins only, and only `id`, the names and `avatar_urls` — never the
 * e-mail address: every admin who can open the editor can call this.
 *
 * `requiredResources` (etc/di.xml of a module that needs it) narrows the list
 * to admins whose role holds every one of them — Notes lists only admins who
 * may READ notes, because a mention e-mails a link the person must be able to
 * open. Without any, every active admin is listed.
 */
class Index extends Action implements HttpGetActionInterface
{
    /**
     * Any signed-in admin: whoever can mention can list. Who appears is
     * narrowed by `requiredResources`, not by who asks.
     */
    const ADMIN_RESOURCE = 'Magento_Backend::admin';

    /** Mirrors `Me::NONCE_HEADER_NAME`. */
    const NONCE_HEADER_NAME = 'X-WP-Nonce';

    /** The sizes WordPress' `avatar_urls` carries, which the client reads by key. */
    const AVATAR_SIZES = [24, 48, 96];

    /**
     * @var CollectionFactory
     */
    private $userCollectionFactory;

    /**
     * @var AclBuilder
     */
    private $aclBuilder;

    /**
     * @var FormKey
     */
    private $formKey;

    /**
     * @var string[]
     */
    private $requiredResources;

    /**
     * @param Context           $context
     * @param CollectionFactory $userCollectionFactory
     * @param AclBuilder        $aclBuilder
     * @param FormKey           $formKey
     * @param string[]          $requiredResources
     */
    public function __construct(
        Context $context,
        CollectionFactory $userCollectionFactory,
        AclBuilder $aclBuilder,
        FormKey $formKey,
        array $requiredResources = []
    ) {
        parent::__construct($context);
        $this->userCollectionFactory = $userCollectionFactory;
        $this->aclBuilder            = $aclBuilder;
        $this->formKey               = $formKey;
        $this->requiredResources     = array_values($requiredResources);
    }

    /**
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        $result     = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $id         = (int) $this->getRequest()->getParam('id', 0);
        $collection = $this->userCollectionFactory->create()->addFieldToFilter('is_active', 1);

        if ($id) {
            $collection->addFieldToFilter('main_table.user_id', $id);
        }

        $acl     = $this->requiredResources ? $this->aclBuilder->getAcl() : null;
        $records = [];

        /** @var User $user */
        foreach ($collection as $user) {
            if ($acl && !$this->holdsAll($acl, (string) $user->getAclRole())) {
                continue;
            }

            $records[] = $this->toRecord($user);
        }

        if ($id) {
            return $records
                ? $result->setData($records[0])
                : $result->setHttpResponseCode(404)->setData([
                    'code'    => 'rest_user_invalid_id',
                    'message' => (string) __('Invalid user ID.'),
                ]);
        }

        return $result
            ->setHeader('X-WP-Total', (string) count($records), true)
            ->setHeader('X-WP-TotalPages', '1', true)
            ->setData($records);
    }

    /**
     * @param \Magento\Framework\Acl $acl
     * @param string                 $roleId
     * @return bool
     */
    private function holdsAll($acl, string $roleId): bool
    {
        if ($roleId === '' || !$acl->hasRole($roleId)) {
            return false;
        }

        foreach ($this->requiredResources as $resource) {
            if (!$acl->hasResource($resource) || !$acl->isAllowed($roleId, $resource)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param User $user
     * @return array
     */
    private function toRecord(User $user): array
    {
        $first = (string) $user->getFirstName();
        $last  = (string) $user->getLastName();
        $name  = trim($first . ' ' . $last);
        // A hash of the address, which Gravatar needs; `d=404` so an admin with
        // no Gravatar gets the client's initials rather than a stock silhouette.
        $hash    = md5(strtolower(trim((string) $user->getEmail())));
        $avatars = [];

        foreach (self::AVATAR_SIZES as $size) {
            $avatars[(string) $size] = 'https://www.gravatar.com/avatar/' . $hash . '?s=' . $size . '&d=404';
        }

        return [
            'id'          => (int) $user->getId(),
            'name'        => $name !== '' ? $name : (string) $user->getUserName(),
            'first_name'  => $first,
            'last_name'   => $last,
            'username'    => (string) $user->getUserName(),
            'slug'        => (string) $user->getUserName(),
            'avatar_urls' => $avatars,
        ];
    }

    /**
     * Accept the form key from the `X-WP-Nonce` header, as `Me` does.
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
