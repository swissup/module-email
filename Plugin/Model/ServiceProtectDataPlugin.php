<?php
declare(strict_types=1);

namespace Swissup\Email\Plugin\Model;

use Magento\Framework\DataObject;
use Swissup\Email\Model\Data\Encryptor;
use Swissup\Email\Model\Service;

class ServiceProtectDataPlugin
{
    /**
     * @var \Swissup\Email\Api\ServiceEncryptorInterface
     */
    private $serviceEncryptor;

    /**
     * @param \Swissup\Email\Api\ServiceEncryptorInterface $serviceEncryptor
     */
    public function __construct(\Swissup\Email\Api\ServiceEncryptorInterface $serviceEncryptor)
    {
        $this->serviceEncryptor = $serviceEncryptor;
    }

    public function afterBeforeSave(Service $subject): void
    {
        if (!$this->isStillEncrypted($subject)) {
            $this->serviceEncryptor->encrypt($subject);
        }
    }

    public function afterAfterSave(Service $subject): void
    {
        $this->serviceEncryptor->decrypt($subject);
    }

    public function afterAfterLoad(Service $subject): void
    {
        $this->serviceEncryptor->decrypt($subject);
    }

    /**
     * Collection items skip afterLoad(), so they hold the raw stored password and have no stored data.
     */
    private function isStillEncrypted(Service $subject): bool
    {
        $password = (string) $subject->getPassword();

        return !$subject->getStoredData()
            && $password === $subject->getOrigData('password')
            && strpos($password, Encryptor::PREFIX) === 0;
    }
}
