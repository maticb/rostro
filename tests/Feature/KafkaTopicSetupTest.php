<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class KafkaTopicSetupTest extends TestCase
{
    public static function settings(): iterable
    {
        yield 'two partitions suffice' => ['2', '2097152', null];
        yield 'larger existing topics' => ['8', '4194304', null];
        yield 'single partition' => ['1', '2097152', 'at least 2 partitions'];
        yield 'undersized dead letters' => ['4', '1024', 'max.message.bytes'];
        yield 'missing partition metadata' => ['', '2097152', 'at least 2 partitions'];
        yield 'missing size metadata' => ['4', '', 'max.message.bytes'];
    }

    #[DataProvider('settings')]
    public function test_initialization_checks_effective_topic_settings(string $partitions, string $maxBytes, ?string $failure): void
    {
        // Stand in for the two Kafka CLI tools without changing the running broker.
        $script = <<<'BASH'
            kafka-topics.sh() {
                if [[ "$*" == *--describe* ]]; then
                    echo "Topic: mt5.trade-events PartitionCount: $PARTITIONS ReplicationFactor: 1"
                fi
            }
            kafka-configs.sh() {
                echo "  max.message.bytes=$MAX_BYTES sensitive=false synonyms={DEFAULT_CONFIG:message.max.bytes=1048588}"
            }
            source docker/init-topics.sh
            BASH;
        $process = new Process(['bash', '-c', $script], base_path(), ['PARTITIONS' => $partitions, 'MAX_BYTES' => $maxBytes]);
        $process->run();

        if ($failure === null) {
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        } else {
            $this->assertFalse($process->isSuccessful());
            $this->assertStringContainsString($failure, $process->getErrorOutput());
        }
    }
}
