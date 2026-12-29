<?php
declare(strict_types=1);

namespace Swissup\Email\Test\Unit\Plugin\Model;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\AbstractModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swissup\Email\Model\Data\Encryptor as DataEncryptor;
use Swissup\Email\Model\Service;
use Swissup\Email\Model\Service\Encryptor as ServiceEncryptor;
use Swissup\Email\Plugin\Model\ServiceProtectDataPlugin;

class ServiceProtectDataPluginTest extends TestCase
{
    private ServiceProtectDataPlugin $plugin;

    protected function setUp(): void
    {
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback('base64_encode');
        $encryptor->method('decrypt')->willReturnCallback('base64_decode');

        $this->plugin = new ServiceProtectDataPlugin(new ServiceEncryptor(new DataEncryptor($encryptor)));
    }

    public static function passwordProvider(): array
    {
        return [
            'plain' => ['secret'],
            'looks encrypted' => ['encrypted:secret'],
        ];
    }

    #[DataProvider('passwordProvider')]
    public function testCollectionItemKeepsStoredPassword(string $password): void
    {
        $stored = $this->encrypted($password);
        $service = $this->collectionItem($stored);

        $service->setData('status', 0);
        $this->assertSame($stored, $this->save($service));
        $this->assertSame($password, $service->getPassword());

        $service->setData('status', 1);
        $this->assertSame($stored, $this->save($service));
    }

    #[DataProvider('passwordProvider')]
    public function testLoadedServiceKeepsStoredPassword(string $password): void
    {
        $stored = $this->encrypted($password);

        $this->assertSame($stored, $this->save($this->loaded($stored)));
    }

    #[DataProvider('passwordProvider')]
    public function testTypedPasswordIsEncrypted(string $password): void
    {
        $services = [
            'new' => $this->service([]),
            'loaded' => $this->loaded($this->encrypted('old')),
            'collection item' => $this->collectionItem($this->encrypted('old')),
        ];

        foreach ($services as $case => $service) {
            $service->setPassword($password);
            $this->assertSame($this->encrypted($password), $this->save($service), $case);
        }
    }

    public function testUnencryptedStoredPasswordOfCollectionItemIsEncrypted(): void
    {
        $this->assertSame($this->encrypted('secret'), $this->save($this->collectionItem('secret')));
    }

    private function encrypted(string $password): string
    {
        return 'encrypted:' . base64_encode($password);
    }

    private function service(array $data): Service
    {
        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AbstractModel::class, '_eventManager'))
            ->setValue($service, $this->createMock(ManagerInterface::class));

        return $service->setData($data);
    }

    private function collectionItem(string $stored): Service
    {
        $service = $this->service(['id' => 5, 'status' => 1, 'password' => $stored]);
        $service->setOrigData();

        return $service;
    }

    private function loaded(string $stored): Service
    {
        $service = $this->service(['id' => 5, 'status' => 1, 'password' => $stored]);
        // same order as in the interceptor and AbstractDb::load()
        $service->afterLoad();
        $this->plugin->afterAfterLoad($service);
        $service->setOrigData();

        return $service;
    }

    private function save(Service $service): string
    {
        $this->plugin->afterBeforeSave($service);
        $written = $service->getPassword();
        (new \ReflectionMethod(AbstractModel::class, 'updateStoredData'))->invoke($service);
        $this->plugin->afterAfterSave($service);

        return $written;
    }
}
