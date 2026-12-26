<?php

declare(strict_types=1);

namespace PhpMqtt\Broker\Auth;

/**
 * Optional: veto keeping a message as the topic's retained one.
 *
 * canPublish() sees only the topic, so an account that may publish a command may also
 * retain it, and a retained command reaches every client that subscribes later: days
 * after it was sent, unattended. An authenticator that also implements this interface
 * is asked about each PUBLISH with the retain flag (an empty one, which deletes the
 * retained message, too) and about a retained will, at CONNECT and again when the will
 * goes out. A refusal refuses the whole PUBLISH, as canPublish() would: it is neither
 * kept nor delivered.
 */
interface RetainAuthorizerInterface
{
    /**
     * @param string $clientId The publisher.
     * @param ?string $username The username the publisher authenticated with.
     * @param string $topicName The topic the message would be retained for.
     */
    public function canRetain(string $clientId, ?string $username, string $topicName): bool;
}
