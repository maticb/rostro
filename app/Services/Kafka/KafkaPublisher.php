<?php

namespace App\Services\Kafka;

use RdKafka\Conf;
use RdKafka\Message;
use RdKafka\Producer;
use RuntimeException;

class KafkaPublisher
{
    public const int MAX_BYTES = 2_097_152;

    private readonly Producer $producer;

    private ?int $deliveryError = null;

    public function __construct(Conf $config)
    {
        $config->set('enable.idempotence', 'true');
        $config->set('acks', 'all');
        $config->set('allow.auto.create.topics', 'false');
        $config->set('message.timeout.ms', '10000');
        $config->set('message.max.bytes', (string) self::MAX_BYTES);
        $config->setDrMsgCb(function (Producer $producer, Message $message) {
            $this->deliveryError = $message->err;
        });
        $this->producer = new Producer($config);
    }

    public function publish(string $topic, ?string $key, ?string $payload, array $headers = []): void
    {
        // One in flight. A drained queue can also mean delivery failed.
        $this->deliveryError = null;
        $destination = $this->producer->newTopic($topic);
        $destination->producev(RD_KAFKA_PARTITION_UA, 0, $payload, $key, $headers);
        $result = $this->producer->flush(11000);
        /** @var int|null $error The delivery callback runs during flush. */
        $error = $this->deliveryError;
        if ($result !== RD_KAFKA_RESP_ERR_NO_ERROR || $error !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            $code = $result ?: ($error ?? RD_KAFKA_RESP_ERR__FAIL);
            throw new RuntimeException('Kafka delivery was not acknowledged', $code);
        }
    }
}
