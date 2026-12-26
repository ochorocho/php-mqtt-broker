<?php

declare(strict_types=1);

namespace PhpMqtt\Broker\Tests\Unit\Handler;

use PhpMqtt\Broker\Auth\AuthenticatorInterface;
use PhpMqtt\Broker\Auth\RetainAuthorizerInterface;
use PhpMqtt\Broker\Connection\Connection;
use PhpMqtt\Broker\Protocol\Packet\ConnackPacket;
use PhpMqtt\Broker\Protocol\Packet\ConnectPacket;
use PhpMqtt\Broker\Protocol\Packet\PublishPacket;
use PhpMqtt\Broker\Protocol\Packet\SubscribePacket;
use PhpMqtt\Broker\Protocol\ProtocolVersion;

/**
 * canPublish() sees only the topic. An authorizer that also implements
 * RetainAuthorizerInterface decides whether a message may stay as the topic's retained
 * one: a retained command would reach every later subscriber, unattended.
 */
final class PacketHandlerRetainAuthorizationTest extends PacketHandlerTestCase
{
    private RetainAuthorizer $authorizer;

    protected function setUp(): void
    {
        $this->authorizer = new RetainAuthorizer();
        $this->makeHandler($this->authorizer);
    }

    public function testARefusedRetainIsNeitherKeptNorDelivered(): void
    {
        $this->authorizer->noRetain = ['nodes/a/command'];
        $subscriber = $this->subscriber();

        $this->publish('nodes/a/command', retain: true);

        self::assertSame(0, $this->handler->getRetainedMessages()->count());
        self::assertSame([], $this->topicsOn($subscriber));
        self::assertContains('publisher:bob:nodes/a/command', $this->authorizer->asked);
    }

    public function testTheSameMessageWithoutRetainGoesThroughAndIsNotAsked(): void
    {
        $this->authorizer->noRetain = ['nodes/a/command'];
        $subscriber = $this->subscriber();

        $this->publish('nodes/a/command');

        self::assertSame(['nodes/a/command'], $this->topicsOn($subscriber));
        self::assertSame([], $this->authorizer->asked);
    }

    public function testAnAllowedRetainIsKept(): void
    {
        $this->publish('status/a', retain: true);

        self::assertSame(1, $this->handler->getRetainedMessages()->count());
    }

    public function testDeletingTheRetainedMessageIsAskedToo(): void
    {
        $this->publish('nodes/a/command', retain: true);
        $this->authorizer->noRetain = ['nodes/a/command'];

        $this->publish('nodes/a/command', retain: true, payload: '');

        self::assertSame(1, $this->handler->getRetainedMessages()->count());
    }

    public function testAFailingAuthorizerRefusesTheRetain(): void
    {
        $this->authorizer->throws = true;

        $this->publish('status/a', retain: true);

        self::assertSame(0, $this->handler->getRetainedMessages()->count());
        self::assertNotSame([], $this->logger->messagesAt('error'));
    }

    public function testARetainedWillThatMayNotBeRetainedRefusesTheConnection(): void
    {
        $this->authorizer->noRetain = ['nodes/a/command'];

        $connection = $this->connectWithWill('nodes/a/command', retain: true);

        self::assertFalse($connection->isConnected());
        $connack = array_values(array_filter($this->sentPackets($connection), static fn($p): bool => $p instanceof ConnackPacket));
        self::assertNotSame(0, $connack[0]->returnCode ?? 0);
    }

    public function testAWillWhoseRetainWasRevokedIsNotSent(): void
    {
        $connection = $this->connectWithWill('nodes/a/command', retain: true);
        self::assertTrue($connection->isConnected());
        $this->authorizer->noRetain = ['nodes/a/command'];

        $this->handler->handleDisconnect($connection, false);

        self::assertSame(0, $this->handler->getRetainedMessages()->count());
    }

    private function subscriber(): Connection
    {
        $connection = $this->connect('alice-phone', username: 'alice');
        $this->handler->handle($connection, new SubscribePacket(1, [['topic' => '#', 'qos' => 1]]));

        return $connection;
    }

    private function publish(string $topic, bool $retain = false, string $payload = 'INSTALL'): Connection
    {
        $publisher = $this->connect('publisher', username: 'bob');
        $this->handler->handle($publisher, new PublishPacket(topicName: $topic, payload: $payload, qos: 0, retain: $retain));

        return $publisher;
    }

    private function connectWithWill(string $topic, bool $retain): Connection
    {
        return $this->connect('node-a', username: 'node', packet: new ConnectPacket(
            protocolName: 'MQTT',
            protocolLevel: ProtocolVersion::V311->value,
            cleanSession: true,
            keepAlive: 60,
            clientId: 'node-a',
            hasWill: true,
            willRetain: $retain,
            willTopic: $topic,
            willPayload: 'INSTALL',
            hasUsername: true,
            username: 'node',
        ));
    }

    /**
     * @return list<string>
     */
    private function topicsOn(Connection $connection): array
    {
        return array_values(array_map(
            static fn(PublishPacket $p): string => $p->topicName,
            array_filter($this->sentPackets($connection), static fn($p): bool => $p instanceof PublishPacket),
        ));
    }
}

final class RetainAuthorizer implements AuthenticatorInterface, RetainAuthorizerInterface
{
    /** @var list<string> topics that may not be retained */
    public array $noRetain = [];

    /** @var list<string> "clientId:username:topic" for every retain asked about */
    public array $asked = [];

    public bool $throws = false;

    public function authenticate(string $clientId, ?string $username, ?string $password): bool
    {
        return true;
    }

    public function canUseClientId(string $clientId, ?string $username): bool
    {
        return true;
    }

    public function canSubscribe(string $clientId, ?string $username, string $topicFilter): bool
    {
        return true;
    }

    public function canPublish(string $clientId, ?string $username, string $topicName): bool
    {
        return true;
    }

    public function canRetain(string $clientId, ?string $username, string $topicName): bool
    {
        $this->asked[] = $clientId . ':' . ($username ?? '<none>') . ':' . $topicName;
        if ($this->throws) {
            throw new \RuntimeException('ACL backend unavailable');
        }

        return !in_array($topicName, $this->noRetain, true);
    }
}
