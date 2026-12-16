-- Inclusive ticket range. Each ticket has the same inputs regardless of batch size.
WITH tickets AS MATERIALIZED (
    SELECT n, decode(md5(n::text), 'hex') AS seed
    FROM generate_series(?::int, ?::int) AS series(n)
), samples AS (
    SELECT n,
           -- Guarantee coverage, then direct a quarter of trades to five busy accounts.
           CASE WHEN n <= 1000 THEN n - 1
                WHEN get_byte(seed, 2) < 64 THEN get_byte(seed, 0) % 5
                ELSE (get_byte(seed, 0) * 256 + get_byte(seed, 1)) % 1000 END AS account_no,
           CASE WHEN get_byte(seed, 3) < 96 THEN get_byte(seed, 3) % 3
                ELSE get_byte(seed, 3) % 20 END AS instrument,
           get_byte(seed, 4) - 128 AS entry_ticks,
           get_byte(seed, 5) - get_byte(seed, 6) AS move_ticks,
           (1 + get_byte(seed, 7) % 100) * 0.01 AS volume,
           get_byte(seed, 8) % 2 = 0 AS is_buy,
           (get_byte(seed, 9) * 256 + get_byte(seed, 10)) % 261 AS weekday,
           (get_byte(seed, 11) * 256 + get_byte(seed, 12)) % 21600 AS seconds,
           1 + (get_byte(seed, 13) * 256 + get_byte(seed, 14)) % 3600 AS duration
    FROM tickets
), instruments (instrument, symbol, anchor, tick, units) AS (
    -- Synthetic USD-quoted contracts. All price and lot arithmetic is NUMERIC.
    VALUES (0,  'EURUSD',  1.08432, 0.00001, 100000),
           (1,  'GBPUSD',  1.27123, 0.00001, 100000),
           (2,  'XAUUSD',  2651.55, 0.01,       100),
           (3,  'AUDUSD',  0.65120, 0.00001, 100000),
           (4,  'NZDUSD',  0.59812, 0.00001, 100000),
           (5,  'XAGUSD',   31.120, 0.001,     5000),
           (6,  'WTIUSD',    73.50, 0.01,       100),
           (7,  'BRENTUSD',  76.25, 0.01,       100),
           (8,  'US500',    5900.0, 0.1,         10),
           (9,  'NAS100',  20900.0, 0.1,         10),
           (10, 'US30',    42900.0, 0.1,         10),
           (11, 'US2000',   2250.0, 0.1,         10),
           (12, 'AAPL',     230.00, 0.01,       100),
           (13, 'MSFT',     420.00, 0.01,       100),
           (14, 'AMZN',     210.00, 0.01,       100),
           (15, 'NVDA',     135.00, 0.01,       100),
           (16, 'META',     610.00, 0.01,       100),
           (17, 'GOOGL',    185.00, 0.01,       100),
           (18, 'TSLA',     310.00, 0.01,       100),
           (19, 'JPM',      245.00, 0.01,       100)
), trades AS (
    SELECT samples.*, symbol, tick, units, anchor + entry_ticks * tick AS entry,
           -- 1 January 2025 is a Wednesday. Skip two weekend days after each Friday.
           TIMESTAMPTZ '2025-01-01 15:00:00+00'
               + (weekday + 2 * ((weekday + 2) / 5)) * INTERVAL '24 hours'
               + seconds * INTERVAL '1 second' AS closed_at
    FROM samples JOIN instruments USING (instrument)
)
SELECT a.id AS account_id, n AS position_id, symbol,
       CASE WHEN is_buy THEN 'buy' ELSE 'sell' END AS side, volume,
       entry AS open_price, entry + move_ticks * tick AS close_price,
       (CASE WHEN is_buy THEN move_ticks ELSE -move_ticks END) * tick * units * volume AS profit,
       closed_at - duration * INTERVAL '1 second' AS opened_at, closed_at
FROM trades JOIN trading_accounts a ON a.login = 9100001 + account_no
