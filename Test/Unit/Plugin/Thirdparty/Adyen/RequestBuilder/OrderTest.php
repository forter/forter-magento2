<?php

namespace Forter\Forter\Test\Unit\Plugin\Thirdparty\Adyen\RequestBuilder;

use Forter\Forter\Model\AbstractApi;
use Forter\Forter\Model\Config;
use Forter\Forter\Model\RequestBuilder\Order as RequestBuilderOrder;
use Forter\Forter\Plugin\Thirdparty\Adyen\RequestBuilder\Order;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Serialize;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;

class OrderTest extends TestCase
{
    public function testStoredPaymentStatusIsUsedWhenNotificationStatusIsMissing(): void
    {
        $this->assertPaymentStatus([], ['paypalPaymentStatus' => 'Completed'], 'Completed');
        $this->assertPaymentStatus([], ['paypalPaymentStatus' => 'Pending'], 'Pending');
    }

    public function testNotificationPaymentStatusTakesPrecedence(): void
    {
        $this->assertPaymentStatus(
            ['paypalPaymentStatus' => 'Pending', 'paypalPayerStatus' => 'verified'],
            ['paypalPaymentStatus' => 'Completed', 'paypalPayerStatus' => 'unverified'],
            'Pending'
        );
    }

    public function testNotificationPayerStatusKeepsItsExistingPrecedence(): void
    {
        $this->assertPaymentStatus(
            ['paypalPayerStatus' => 'verified'],
            ['paypalPaymentStatus' => 'Completed'],
            'verified'
        );
    }

    public function testNullNotificationStatusFallsBackToStoredStatus(): void
    {
        $this->assertPaymentStatus(
            ['paypalPaymentStatus' => null, 'paypalPayerStatus' => null],
            ['paypalPaymentStatus' => 'Pending'],
            'Pending'
        );
    }

    public function testMissingStatusIsNotInvented(): void
    {
        foreach ([null, [], ['paypalPaymentStatus' => null, 'paypalPayerStatus' => null], 'invalid', 42] as $data) {
            $this->assertPaymentStatus([], $data, null);
        }
    }

    public function testStoredPaymentStatusTakesPrecedenceOverStoredPayerStatus(): void
    {
        $this->assertPaymentStatus(
            [],
            ['paypalPaymentStatus' => 'Pending', 'paypalPayerStatus' => 'verified'],
            'Pending'
        );
    }

    public function testStoredPayerStatusIsUsedWhenStoredPaymentStatusIsUnavailable(): void
    {
        $this->assertPaymentStatus([], ['paypalPayerStatus' => 'verified'], 'verified');
        $this->assertPaymentStatus([], ['paypalPaymentStatus' => null, 'paypalPayerStatus' => 'verified'], 'verified');
    }

    public function testNotificationStatusDoesNotRequireValidStoredData(): void
    {
        $this->assertPaymentStatus(['paypalPaymentStatus' => 'Pending'], 'invalid', 'Pending');
    }

    private function assertPaymentStatus(array $notificationData, $storedData, ?string $expected): void
    {
        foreach (['adyen_paypal', 'adyen_hpp'] as $method) {
            $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()
                ->onlyMethods(['getMethod'])->getMock();
            $payment->expects($this->once())->method('getMethod')->willReturn($method);
            $payment->setCcType('paypal');
            if ($storedData !== null) {
                $payment->setAdditionalInformation('additionalData', $storedData);
            }
            $serializer = new Serialize();
            $notification = new DataObject([
                'additional_data' => $serializer->serialize($notificationData),
                'payment_method' => 'paypal'
            ]);
            $collection = new class ($notification) extends DataObject {
                public function __construct(DataObject $notification)
                {
                    parent::__construct(['first_item' => $notification, 'size' => 1]);
                }

                public function addFilter($field, $value, $condition)
                {
                    return $this;
                }
            };
            $factory = new class ($collection) {
                /** @var DataObject */
                private $collection;

                public function __construct(DataObject $collection)
                {
                    $this->collection = $collection;
                }

                public function create()
                {
                    return $this->collection;
                }
            };
            $objectManager = $this->createMock(ObjectManagerInterface::class);
            $objectManager->expects($this->once())->method('create')
                ->with('Adyen\Payment\Model\ResourceModel\Notification\CollectionFactory')->willReturn($factory);
            $config = $this->createStub(Config::class);
            $config->method('isEnabled')->willReturn(true);
            $api = $this->createMock(AbstractApi::class);
            $api->expects($this->never())->method('reportToForterOnCatch');
            $plugin = new Order($config, $api, $objectManager, $serializer);
            $result = $plugin->aroundBuildTransaction(
                $this->createStub(RequestBuilderOrder::class),
                function () {
                    return ['orderId' => 'test-order', 'payment' => [[]]];
                },
                new DataObject(['payment' => $payment]),
                'post'
            );
            $paypal = $result['payment'][0]['paypal'];
            if ($expected === null) {
                $this->assertArrayNotHasKey('paymentStatus', $paypal, $method);
            } else {
                $this->assertArrayHasKey('paymentStatus', $paypal, $method);
                $this->assertSame($expected, $paypal['paymentStatus'], $method);
            }
        }
    }
}
