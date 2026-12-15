#!/usr/bin/env bash
set -euo pipefail

export PATH="/opt/kafka/bin:$PATH"
broker=kafka:9092
dlq_bytes=2097152

for topic in mt5.trade-events mt5.trade-events.dlq; do
    # Leave space for the reason and source coordinates on a full-size record.
    options=()
    if [[ "$topic" == *.dlq ]]; then
        options+=(--config max.message.bytes="$dlq_bytes")
    fi
    kafka-topics.sh --bootstrap-server "$broker" --create --if-not-exists \
        --topic "$topic" --partitions 4 --replication-factor 1 "${options[@]}"
done

# Creation is a no-op on reused volumes. Avoid silently repartitioning a live stream.
source_info=$(kafka-topics.sh --bootstrap-server "$broker" --describe --topic '^mt5\.trade-events$')
if [[ ! $source_info =~ PartitionCount:[[:space:]]*([0-9]+) ]] || (( BASH_REMATCH[1] < 2 )); then
    echo "mt5.trade-events needs at least 2 partitions. Check the existing topic before starting both consumers." >&2
    exit 1
fi

dlq_info=$(kafka-configs.sh --bootstrap-server "$broker" --describe --entity-type topics \
    --entity-name mt5.trade-events.dlq --all)
if [[ ! $dlq_info =~ (^|[[:space:]])max\.message\.bytes=([0-9]+)([[:space:]]|$) ]] || (( BASH_REMATCH[2] < dlq_bytes )); then
    echo "Set max.message.bytes on mt5.trade-events.dlq to at least $dlq_bytes before starting consumers." >&2
    exit 1
fi
