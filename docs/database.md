# دیتابیس

این سند با `php scripts/erd.php` از روی دیتابیس ساخته شده است؛ دستی ویرایش نکنید.

- ۵۵ جدول اصلی، به‌جز جدول‌های صف، کش و نشست خود لاراول
- مبلغ‌ها تومان و عدد صحیح‌اند (`payments.payable_rial` ریال است)، حجم‌ها بایت و زمان‌ها UTC
- `bot_id` خالی یعنی مشترک بین همه ربات‌ها
- موجودی کاربر فقط از راه `wallet_transactions` و `WalletService` عوض می‌شود و هر تراکنش کلید یکتا دارد
- بیشتر جدول‌ها `deleted_at` (سطل زباله) و `active_from` / `active_until` (زمان‌بندی خودکار) دارند

## ربات، مدیران و تنظیمات

```mermaid
erDiagram
    roles ||--o{ admins : role_id
    bots |o--o{ bot_buttons : bot_id
    bot_buttons |o--o{ bot_buttons : parent_id
    bots |o--o{ required_channels : bot_id
    bots {
        bigint id PK
        char uuid
        varchar name
        varchar username
        bigint telegram_id
        text token
        char token_hash
        varchar webhook_secret
        varchar type
    }
    admins {
        bigint id PK
        bigint role_id FK
        varchar name
        varchar email
        varchar password
        bigint telegram_id
        longtext bot_ids
        longtext allowed_ips
        text two_factor_secret
        text two_factor_recovery
    }
    roles {
        bigint id PK
        varchar name
        varchar slug
        longtext permissions
        tinyint is_system
        tinyint is_active
    }
    settings {
        bigint id PK
        bigint bot_id
        varchar key
        longtext value
        tinyint is_encrypted
    }
    bot_texts {
        bigint id PK
        bigint bot_id
        varchar locale
        varchar key
        text value
    }
    bot_buttons {
        bigint id PK
        bigint bot_id FK
        bigint parent_id FK
        varchar key
        varchar keyboard
        varchar text
        varchar emoji
        varchar style
        varchar action
        longtext payload
        int row
    }
    required_channels {
        bigint id PK
        bigint bot_id FK
        varchar title
        varchar chat_id
        varchar invite_link
        tinyint is_active
    }
    activity_logs {
        bigint id PK
        varchar actor_type
        bigint actor_id
        varchar actor_name
        varchar action
        varchar subject_type
        bigint subject_id
        varchar subject_label
        longtext before
    }
```

<details><summary><code>bots</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `uuid` | char(36) |  |
| `name` | varchar(80) |  |
| `username` | varchar(64)، اختیاری |  |
| `telegram_id` | bigint(20)، اختیاری |  |
| `token` | text | رمزنگاری‌شده |
| `token_hash` | char(64) |  |
| `webhook_secret` | varchar(64) |  |
| `type` | varchar(20) | main، branch یا reseller |
| `reseller_id` | bigint(20) unsigned، اختیاری |  |
| `locale` | varchar(5) |  |
| `logo` | varchar(200)، اختیاری |  |
| `color` | varchar(9) |  |
| `description` | varchar(500)، اختیاری |  |
| `is_active` | tinyint(1) |  |
| `webhook_set_at` | timestamp، اختیاری |  |
| `last_update_at` | timestamp، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>admins</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `role_id` | bigint(20) unsigned | → `roles` |
| `name` | varchar(80) |  |
| `email` | varchar(120) |  |
| `password` | varchar(255) |  |
| `telegram_id` | bigint(20)، اختیاری |  |
| `bot_ids` | longtext، اختیاری | خالی یعنی دسترسی به همه ربات‌ها |
| `allowed_ips` | longtext، اختیاری |  |
| `two_factor_secret` | text، اختیاری |  |
| `two_factor_recovery` | text، اختیاری |  |
| `two_factor_counter` | bigint(20) unsigned |  |
| `two_factor_at` | timestamp، اختیاری |  |
| `preferences` | longtext، اختیاری |  |
| `is_active` | tinyint(1) |  |
| `last_login_at` | timestamp، اختیاری |  |
| `last_login_ip` | varchar(45)، اختیاری |  |
| `remember_token` | varchar(100)، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>roles</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `name` | varchar(60) |  |
| `slug` | varchar(60) |  |
| `permissions` | longtext |  |
| `is_system` | tinyint(1) |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>settings</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned | صفر یعنی تنظیم سراسری |
| `key` | varchar(120) |  |
| `value` | longtext، اختیاری |  |
| `is_encrypted` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>bot_texts</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned | صفر یعنی همه ربات‌ها |
| `locale` | varchar(5) |  |
| `key` | varchar(120) |  |
| `value` | text |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>bot_buttons</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `parent_id` | bigint(20) unsigned، اختیاری | → `bot_buttons` |
| `key` | varchar(60)، اختیاری | کلید دکمه‌های پیش‌فرض سیستم |
| `keyboard` | varchar(10) | inline یا reply |
| `text` | varchar(80) |  |
| `emoji` | varchar(16)، اختیاری |  |
| `style` | varchar(12)، اختیاری | primary، success یا danger |
| `action` | varchar(20) |  |
| `payload` | longtext، اختیاری |  |
| `row` | int(10) unsigned |  |
| `sort` | int(10) unsigned |  |
| `conditions` | longtext، اختیاری |  |
| `is_system` | tinyint(1) |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>required_channels</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `title` | varchar(100) |  |
| `chat_id` | varchar(64) |  |
| `invite_link` | varchar(200)، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>activity_logs</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `actor_type` | varchar(40)، اختیاری |  |
| `actor_id` | bigint(20) unsigned، اختیاری |  |
| `actor_name` | varchar(120)، اختیاری |  |
| `action` | varchar(60) |  |
| `subject_type` | varchar(60)، اختیاری |  |
| `subject_id` | bigint(20) unsigned، اختیاری |  |
| `subject_label` | varchar(160)، اختیاری |  |
| `before` | longtext، اختیاری |  |
| `after` | longtext، اختیاری |  |
| `ip` | varchar(45)، اختیاری |  |
| `created_at` | timestamp |  |

</details>

## مشتری، کیف پول و حساب نرم‌افزار

```mermaid
erDiagram
    bots ||--o{ users : bot_id
    users |o--o{ users : referrer_id
    bots ||--o{ wallet_transactions : bot_id
    users ||--o{ wallet_transactions : user_id
    bots ||--o{ app_accounts : bot_id
    services |o--o{ app_accounts : service_id
    users ||--o{ app_accounts : user_id
    app_accounts ||--o{ app_devices : app_account_id
    app_accounts |o--o{ app_login_logs : app_account_id
    bots |o--o{ notices : bot_id
    users {
        bigint id PK
        char uuid
        bigint bot_id FK
        bigint telegram_id
        varchar external_id
        varchar username
        varchar first_name
        varchar last_name
        varchar phone
        timestamp phone_verified_at
        bigint referrer_id FK
    }
    wallet_transactions {
        bigint id PK
        bigint user_id FK
        bigint bot_id FK
        varchar type
        bigint amount
        bigint balance_after
        varchar description
        varchar reference_type
        bigint reference_id
        varchar idempotency_key
        longtext meta
    }
    app_accounts {
        bigint id PK
        bigint bot_id FK
        bigint user_id FK
        bigint service_id FK
        varchar username
        varchar password
        text password_encrypted
        smallint max_devices
        tinyint is_active
        smallint failed_attempts
        timestamp locked_until
        timestamp last_login_at
    }
    app_devices {
        bigint id PK
        bigint app_account_id FK
        varchar device_id
        varchar name
        varchar platform
        varchar app_version
        char access_hash
        char refresh_hash
        char previous_refresh_hash
        timestamp access_expires_at
    }
    app_login_logs {
        bigint id PK
        bigint app_account_id FK
        varchar username
        tinyint success
        varchar reason
        varchar ip
        varchar user_agent
    }
    notices {
        bigint id PK
        bigint bot_id FK
        varchar title
        text body
        varchar level
        tinyint is_active
    }
```

<details><summary><code>users</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `uuid` | char(36) |  |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `telegram_id` | bigint(20)، اختیاری | خالی یعنی مشتری سایت که هنوز ربات را باز نکرده |
| `external_id` | varchar(100)، اختیاری | شناسه مشتری در سایت یا سیستم دیگر |
| `username` | varchar(64)، اختیاری |  |
| `first_name` | varchar(120)، اختیاری |  |
| `last_name` | varchar(120)، اختیاری |  |
| `phone` | varchar(20)، اختیاری |  |
| `phone_verified_at` | timestamp، اختیاری |  |
| `locale` | varchar(5) |  |
| `balance` | bigint(20) | تومان |
| `credit_limit` | bigint(20) unsigned | سقف بدهی مجاز |
| `points` | int(10) unsigned |  |
| `referral_code` | varchar(16) |  |
| `referrer_id` | bigint(20) unsigned، اختیاری | → `users` |
| `tracking_link_id` | bigint(20) unsigned، اختیاری |  |
| `is_active` | tinyint(1) | غیرفعال یعنی مسدود |
| `block_reason` | varchar(200)، اختیاری |  |
| `has_blocked_bot` | tinyint(1) |  |
| `state` | longtext، اختیاری | مرحله فعلی گفتگو |
| `notify` | longtext، اختیاری |  |
| `tags` | longtext، اختیاری |  |
| `note` | text، اختیاری |  |
| `test_used_at` | timestamp، اختیاری |  |
| `captcha_passed_at` | timestamp، اختیاری |  |
| `last_seen_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>wallet_transactions</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `user_id` | bigint(20) unsigned | → `users` |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `type` | varchar(30) |  |
| `amount` | bigint(20) | مثبت واریز، منفی برداشت |
| `balance_after` | bigint(20) |  |
| `description` | varchar(250)، اختیاری |  |
| `reference_type` | varchar(40)، اختیاری |  |
| `reference_id` | bigint(20) unsigned، اختیاری |  |
| `idempotency_key` | varchar(120)، اختیاری |  |
| `meta` | longtext، اختیاری |  |
| `created_at` | timestamp |  |

</details>

<details><summary><code>app_accounts</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `user_id` | bigint(20) unsigned | → `users` |
| `service_id` | bigint(20) unsigned، اختیاری | → `services` خالی یعنی حساب واحد برای همه سرویس‌ها |
| `username` | varchar(40) |  |
| `password` | varchar(255) |  |
| `password_encrypted` | text، اختیاری |  |
| `max_devices` | smallint(5) unsigned |  |
| `is_active` | tinyint(1) |  |
| `failed_attempts` | smallint(5) unsigned |  |
| `locked_until` | timestamp، اختیاری |  |
| `last_login_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>app_devices</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `app_account_id` | bigint(20) unsigned | → `app_accounts` |
| `device_id` | varchar(120) |  |
| `name` | varchar(100)، اختیاری |  |
| `platform` | varchar(20)، اختیاری |  |
| `app_version` | varchar(20)، اختیاری |  |
| `access_hash` | char(64)، اختیاری |  |
| `refresh_hash` | char(64)، اختیاری |  |
| `previous_refresh_hash` | char(64)، اختیاری |  |
| `access_expires_at` | timestamp، اختیاری |  |
| `refresh_expires_at` | timestamp، اختیاری |  |
| `ip` | varchar(45)، اختیاری |  |
| `last_seen_at` | timestamp، اختیاری |  |
| `revoked_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>app_login_logs</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `app_account_id` | bigint(20) unsigned، اختیاری | → `app_accounts` |
| `username` | varchar(60) |  |
| `success` | tinyint(1) |  |
| `reason` | varchar(60)، اختیاری |  |
| `ip` | varchar(45)، اختیاری |  |
| `user_agent` | varchar(200)، اختیاری |  |
| `created_at` | timestamp |  |

</details>

<details><summary><code>notices</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `title` | varchar(120) |  |
| `body` | text |  |
| `level` | varchar(10) |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

## محصول و سرور

```mermaid
erDiagram
    bots |o--o{ brands : bot_id
    bots |o--o{ categories : bot_id
    brands |o--o{ categories : brand_id
    categories |o--o{ categories : parent_id
    bots |o--o{ products : bot_id
    categories |o--o{ products : category_id
    bots |o--o{ product_prices : bot_id
    products ||--o{ product_prices : product_id
    products ||--o{ product_server : product_id
    servers ||--o{ product_server : server_id
    bots |o--o{ servers : bot_id
    locations |o--o{ servers : location_id
    servers ||--o{ inbounds : server_id
    products ||--o{ stock_items : product_id
    servers |o--o{ stock_items : server_id
    brands {
        bigint id PK
        bigint bot_id FK
        varchar name
        varchar emoji
        varchar logo
        varchar color
        text description
        tinyint is_active
    }
    categories {
        bigint id PK
        bigint bot_id FK
        bigint brand_id FK
        bigint parent_id FK
        varchar name
        varchar emoji
        varchar image
        text description
        tinyint is_active
    }
    products {
        bigint id PK
        bigint bot_id FK
        bigint category_id FK
        varchar name
        varchar type
        bigint volume_bytes
        int days
        smallint device_limit
        varchar protocol
        bigint price
        decimal price_usd
    }
    product_prices {
        bigint id PK
        bigint product_id FK
        bigint bot_id FK
        bigint tier_id
        bigint price
        decimal price_usd
        tinyint is_hidden
    }
    product_server {
        bigint id PK
        bigint product_id FK
        bigint server_id FK
        longtext inbounds
    }
    servers {
        bigint id PK
        bigint bot_id FK
        bigint location_id FK
        varchar name
        varchar driver
        varchar driver_version
        varchar base_url
        text credentials
        longtext capabilities
        longtext structure
        longtext options
    }
    inbounds {
        bigint id PK
        bigint server_id FK
        varchar remote_id
        varchar name
        varchar protocol
        int port
        tinyint remote_enabled
        timestamp missing_at
        varchar note
        tinyint is_active
    }
    locations {
        bigint id PK
        varchar name
        char country
        tinyint is_active
    }
    stock_items {
        bigint id PK
        bigint product_id FK
        bigint server_id FK
        text content
        char content_hash
        varchar status
        bigint service_id
        timestamp sold_at
        tinyint is_active
    }
```

<details><summary><code>brands</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `name` | varchar(80) |  |
| `emoji` | varchar(16)، اختیاری |  |
| `logo` | varchar(200)، اختیاری |  |
| `color` | varchar(9) |  |
| `description` | text، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>categories</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `brand_id` | bigint(20) unsigned، اختیاری | → `brands` |
| `parent_id` | bigint(20) unsigned، اختیاری | → `categories` |
| `name` | varchar(80) |  |
| `emoji` | varchar(16)، اختیاری |  |
| `image` | varchar(200)، اختیاری |  |
| `description` | text، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>products</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `category_id` | bigint(20) unsigned، اختیاری | → `categories` |
| `name` | varchar(100) |  |
| `type` | varchar(20) |  |
| `volume_bytes` | bigint(20) unsigned | صفر یعنی نامحدود |
| `days` | int(10) unsigned | صفر یعنی نامحدود |
| `device_limit` | smallint(5) unsigned |  |
| `protocol` | varchar(40)، اختیاری |  |
| `price` | bigint(20) unsigned | تومان |
| `price_usd` | decimal(12,4)، اختیاری |  |
| `sale_price` | bigint(20) unsigned، اختیاری |  |
| `sale_from` | timestamp، اختیاری |  |
| `sale_until` | timestamp، اختیاری |  |
| `cost` | bigint(20) unsigned |  |
| `custom` | longtext، اختیاری | قیمت هر گیگ و روز برای پلن دلخواه |
| `quantity_discounts` | longtext، اختیاری |  |
| `options` | longtext، اختیاری |  |
| `stock` | int(10) unsigned، اختیاری |  |
| `sold_count` | int(10) unsigned |  |
| `max_per_user` | int(10) unsigned، اختیاری |  |
| `audience` | varchar(20) |  |
| `description` | text، اختیاری |  |
| `image` | varchar(200)، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>product_prices</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `product_id` | bigint(20) unsigned | → `products` |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `tier_id` | bigint(20) unsigned، اختیاری |  |
| `price` | bigint(20) unsigned، اختیاری |  |
| `price_usd` | decimal(12,4)، اختیاری |  |
| `is_hidden` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>product_server</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `product_id` | bigint(20) unsigned | → `products` |
| `server_id` | bigint(20) unsigned | → `servers` |
| `inbounds` | longtext، اختیاری |  |

</details>

<details><summary><code>servers</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` خالی یعنی مشترک بین همه ربات‌ها |
| `location_id` | bigint(20) unsigned، اختیاری | → `locations` |
| `name` | varchar(80) |  |
| `driver` | varchar(40) |  |
| `driver_version` | varchar(40)، اختیاری |  |
| `base_url` | varchar(300)، اختیاری |  |
| `credentials` | text، اختیاری | رمزنگاری‌شده |
| `capabilities` | longtext، اختیاری |  |
| `structure` | longtext، اختیاری |  |
| `options` | longtext، اختیاری |  |
| `sub_domain` | varchar(200)، اختیاری |  |
| `capacity` | int(10) unsigned، اختیاری | حداکثر سرویس فعال |
| `weight` | int(10) unsigned |  |
| `monthly_cost` | bigint(20) unsigned | تومان، برای محاسبه سود |
| `status` | varchar(12) |  |
| `ping_ms` | int(10) unsigned، اختیاری |  |
| `failures` | smallint(5) unsigned |  |
| `last_error` | varchar(500)، اختیاری |  |
| `checked_at` | timestamp، اختیاری |  |
| `accepts_sales` | tinyint(1) |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>inbounds</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `server_id` | bigint(20) unsigned | → `servers` |
| `remote_id` | varchar(120) | شناسه روی پنل |
| `name` | varchar(120) |  |
| `protocol` | varchar(40)، اختیاری |  |
| `port` | int(10) unsigned، اختیاری |  |
| `remote_enabled` | tinyint(1) | وضعیت روی خود پنل |
| `missing_at` | timestamp، اختیاری | از پنل حذف شده است |
| `note` | varchar(300)، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>locations</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `name` | varchar(60) |  |
| `country` | char(2)، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>stock_items</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `product_id` | bigint(20) unsigned | → `products` |
| `server_id` | bigint(20) unsigned، اختیاری | → `servers` |
| `content` | text | رمزنگاری‌شده |
| `content_hash` | char(64) |  |
| `status` | varchar(12) |  |
| `service_id` | bigint(20) unsigned، اختیاری |  |
| `sold_at` | timestamp، اختیاری |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

## سفارش، پرداخت و سرویس

```mermaid
erDiagram
    bots ||--o{ orders : bot_id
    coupons |o--o{ orders : coupon_id
    products |o--o{ orders : product_id
    users ||--o{ orders : user_id
    bank_cards |o--o{ payments : bank_card_id
    bots ||--o{ payments : bot_id
    orders |o--o{ payments : order_id
    payment_methods |o--o{ payments : payment_method_id
    users ||--o{ payments : user_id
    bots |o--o{ payment_methods : bot_id
    bots |o--o{ bank_cards : bot_id
    bots |o--o{ crypto_wallets : bot_id
    payments |o--o{ bank_sms : payment_id
    bots ||--o{ services : bot_id
    orders |o--o{ services : order_id
    products |o--o{ services : product_id
    servers |o--o{ services : server_id
    users ||--o{ services : user_id
    services ||--o{ service_events : service_id
    bots |o--o{ coupons : bot_id
    users |o--o{ coupons : user_id
    coupons ||--o{ coupon_usages : coupon_id
    orders ||--o{ coupon_usages : order_id
    users ||--o{ coupon_usages : user_id
    bots |o--o{ gift_cards : bot_id
    gift_cards ||--o{ gift_card_redemptions : gift_card_id
    users ||--o{ gift_card_redemptions : user_id
    orders {
        bigint id PK
        varchar code
        varchar external_ref
        bigint bot_id FK
        bigint user_id FK
        bigint product_id FK
        bigint service_id
        bigint reseller_id
        varchar type
        varchar status
        int quantity
        bigint subtotal
        bigint coupon_id FK
    }
    payments {
        bigint id PK
        char uuid
        bigint bot_id FK
        bigint user_id FK
        bigint order_id FK
        bigint payment_method_id FK
        bigint bank_card_id FK
        varchar gateway
        varchar status
        bigint amount
        bigint fee
        bigint payable_rial
        varchar currency
        decimal crypto_amount
    }
    payment_methods {
        bigint id PK
        bigint bot_id FK
        varchar gateway
        varchar title
        varchar emoji
        text config
        bigint min_amount
        bigint max_amount
        decimal fee_percent
        bigint fee_fixed
    }
    bank_cards {
        bigint id PK
        bigint bot_id FK
        varchar number
        varchar holder
        varchar bank
        varchar sheba
        bigint daily_limit
        timestamp last_used_at
        tinyint is_active
    }
    crypto_wallets {
        bigint id PK
        bigint bot_id FK
        varchar network
        varchar address
        varchar label
        tinyint is_active
    }
    bank_sms {
        bigint id PK
        char hash
        varchar sender
        text body
        bigint amount_rial
        bigint payment_id FK
    }
    exchange_rates {
        bigint id PK
        varchar symbol
        decimal toman
        varchar source
        timestamp fetched_at
    }
    services {
        bigint id PK
        char uuid
        bigint bot_id FK
        bigint user_id FK
        bigint product_id FK
        bigint server_id FK
        bigint order_id FK
        bigint reseller_id
        varchar name
        varchar panel_username
        varchar panel_id
        varchar sub_token
        bigint volume_bytes
        bigint used_bytes
    }
    service_events {
        bigint id PK
        bigint service_id FK
        varchar type
        varchar actor
        longtext meta
    }
    coupons {
        bigint id PK
        bigint bot_id FK
        bigint user_id FK
        varchar code
        varchar type
        bigint value
        bigint max_discount
        bigint min_order
        int usage_limit
        int per_user_limit
        int used_count
    }
    coupon_usages {
        bigint id PK
        bigint coupon_id FK
        bigint user_id FK
        bigint order_id FK
        bigint amount
    }
    gift_cards {
        bigint id PK
        bigint bot_id FK
        varchar code
        bigint amount
        int max_uses
        int used_count
        bigint purchased_by
        varchar note
        tinyint is_active
    }
    gift_card_redemptions {
        bigint id PK
        bigint gift_card_id FK
        bigint user_id FK
    }
```

<details><summary><code>orders</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `code` | varchar(20) |  |
| `external_ref` | varchar(100)، اختیاری | شماره سفارش در سایت فروشنده؛ جلوی ثبت تکراری را می‌گیرد |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `user_id` | bigint(20) unsigned | → `users` |
| `product_id` | bigint(20) unsigned، اختیاری | → `products` |
| `service_id` | bigint(20) unsigned، اختیاری |  |
| `reseller_id` | bigint(20) unsigned، اختیاری |  |
| `type` | varchar(20) |  |
| `status` | varchar(20) |  |
| `quantity` | int(10) unsigned |  |
| `subtotal` | bigint(20) unsigned |  |
| `discount` | bigint(20) unsigned |  |
| `total` | bigint(20) unsigned |  |
| `cost` | bigint(20) unsigned |  |
| `coupon_id` | bigint(20) unsigned، اختیاری | → `coupons` |
| `payload` | longtext، اختیاری |  |
| `lines` | longtext، اختیاری | ریز محاسبه قیمت |
| `attempts` | tinyint(3) unsigned |  |
| `error` | varchar(500)، اختیاری |  |
| `expires_at` | timestamp، اختیاری |  |
| `paid_at` | timestamp، اختیاری |  |
| `completed_at` | timestamp، اختیاری |  |
| `reminded_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>payments</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `uuid` | char(36) |  |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `user_id` | bigint(20) unsigned | → `users` |
| `order_id` | bigint(20) unsigned، اختیاری | → `orders` |
| `payment_method_id` | bigint(20) unsigned، اختیاری | → `payment_methods` |
| `bank_card_id` | bigint(20) unsigned، اختیاری | → `bank_cards` |
| `gateway` | varchar(40) |  |
| `status` | varchar(20) |  |
| `amount` | bigint(20) unsigned | مبلغی که به کیف پول می‌نشیند، تومان |
| `fee` | bigint(20) unsigned |  |
| `payable_rial` | bigint(20) unsigned | مبلغ دقیق قابل پرداخت، ریال |
| `currency` | varchar(12) |  |
| `crypto_amount` | decimal(24,8)، اختیاری |  |
| `rate` | decimal(20,4)، اختیاری |  |
| `authority` | varchar(190)، اختیاری |  |
| `reference` | varchar(190)، اختیاری | کد پیگیری بانک |
| `txid` | varchar(190)، اختیاری |  |
| `receipt` | varchar(300)، اختیاری |  |
| `receipt_hash` | char(64)، اختیاری |  |
| `meta` | longtext، اختیاری |  |
| `error` | varchar(500)، اختیاری |  |
| `reviewed_by` | bigint(20) unsigned، اختیاری |  |
| `expires_at` | timestamp، اختیاری |  |
| `checked_at` | timestamp، اختیاری |  |
| `paid_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>payment_methods</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` خالی یعنی همه ربات‌ها |
| `gateway` | varchar(40) |  |
| `title` | varchar(80) |  |
| `emoji` | varchar(16)، اختیاری |  |
| `config` | text، اختیاری | کلیدهای درگاه، رمزنگاری‌شده |
| `min_amount` | bigint(20) unsigned |  |
| `max_amount` | bigint(20) unsigned، اختیاری |  |
| `fee_percent` | decimal(5,2) |  |
| `fee_fixed` | bigint(20) unsigned |  |
| `audience` | varchar(20) |  |
| `product_ids` | longtext، اختیاری |  |
| `instructions` | text، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>bank_cards</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `number` | varchar(19) |  |
| `holder` | varchar(80) |  |
| `bank` | varchar(40)، اختیاری |  |
| `sheba` | varchar(26)، اختیاری |  |
| `daily_limit` | bigint(20) unsigned، اختیاری | سقف دریافت روزانه، تومان |
| `last_used_at` | timestamp، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>crypto_wallets</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `network` | varchar(20) |  |
| `address` | varchar(120) |  |
| `label` | varchar(60)، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>bank_sms</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `hash` | char(64) |  |
| `sender` | varchar(40)، اختیاری |  |
| `body` | text |  |
| `amount_rial` | bigint(20) unsigned، اختیاری |  |
| `payment_id` | bigint(20) unsigned، اختیاری | → `payments` |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>exchange_rates</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `symbol` | varchar(12) |  |
| `toman` | decimal(20,4) |  |
| `source` | varchar(40) |  |
| `fetched_at` | timestamp |  |

</details>

<details><summary><code>services</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `uuid` | char(36) |  |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `user_id` | bigint(20) unsigned | → `users` |
| `product_id` | bigint(20) unsigned، اختیاری | → `products` |
| `server_id` | bigint(20) unsigned، اختیاری | → `servers` |
| `order_id` | bigint(20) unsigned، اختیاری | → `orders` |
| `reseller_id` | bigint(20) unsigned، اختیاری |  |
| `name` | varchar(80) |  |
| `panel_username` | varchar(80) |  |
| `panel_id` | varchar(120)، اختیاری | شناسه کاربر در پنل VPN |
| `sub_token` | varchar(48) |  |
| `volume_bytes` | bigint(20) unsigned |  |
| `used_bytes` | bigint(20) unsigned |  |
| `days` | int(10) unsigned |  |
| `device_limit` | smallint(5) unsigned |  |
| `starts_at` | timestamp، اختیاری |  |
| `expires_at` | timestamp، اختیاری |  |
| `status` | varchar(12) |  |
| `is_active` | tinyint(1) |  |
| `disabled_by` | varchar(10)، اختیاری | user، admin یا system |
| `auto_renew` | tinyint(1) |  |
| `is_test` | tinyint(1) |  |
| `links` | longtext، اختیاری | رمزنگاری‌شده |
| `secrets` | longtext، اختیاری | رمزنگاری‌شده؛ UUID و رمزهای کاربر در پنل VPN |
| `upstream_url` | varchar(500)، اختیاری |  |
| `inbounds` | longtext، اختیاری |  |
| `meta` | longtext، اختیاری |  |
| `notices` | longtext، اختیاری | یادآورهای ارسال‌شده در این دوره |
| `price_paid` | bigint(20) unsigned |  |
| `online_at` | timestamp، اختیاری |  |
| `synced_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>service_events</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `service_id` | bigint(20) unsigned | → `services` |
| `type` | varchar(30) |  |
| `actor` | varchar(60)، اختیاری |  |
| `meta` | longtext، اختیاری |  |
| `created_at` | timestamp |  |

</details>

<details><summary><code>coupons</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `user_id` | bigint(20) unsigned، اختیاری | → `users` اختصاصی برای یک کاربر |
| `code` | varchar(40) |  |
| `type` | varchar(10) |  |
| `value` | bigint(20) unsigned |  |
| `max_discount` | bigint(20) unsigned، اختیاری |  |
| `min_order` | bigint(20) unsigned |  |
| `usage_limit` | int(10) unsigned، اختیاری |  |
| `per_user_limit` | int(10) unsigned |  |
| `used_count` | int(10) unsigned |  |
| `product_ids` | longtext، اختیاری |  |
| `first_purchase_only` | tinyint(1) |  |
| `audience` | varchar(20) |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>coupon_usages</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `coupon_id` | bigint(20) unsigned | → `coupons` |
| `user_id` | bigint(20) unsigned | → `users` |
| `order_id` | bigint(20) unsigned | → `orders` |
| `amount` | bigint(20) unsigned |  |
| `created_at` | timestamp |  |

</details>

<details><summary><code>gift_cards</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `code` | varchar(40) |  |
| `amount` | bigint(20) unsigned | مبلغ شارژ کیف پول، تومان |
| `max_uses` | int(10) unsigned |  |
| `used_count` | int(10) unsigned |  |
| `purchased_by` | bigint(20) unsigned، اختیاری |  |
| `note` | varchar(200)، اختیاری |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>gift_card_redemptions</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `gift_card_id` | bigint(20) unsigned | → `gift_cards` |
| `user_id` | bigint(20) unsigned | → `users` |
| `created_at` | timestamp |  |

</details>

## نمایندگی

```mermaid
erDiagram
    admins |o--o{ resellers : admin_id
    resellers |o--o{ resellers : parent_id
    reseller_tiers |o--o{ resellers : tier_id
    users ||--o{ resellers : user_id
    bots ||--o{ reseller_requests : bot_id
    users ||--o{ reseller_requests : user_id
    resellers ||--o{ reseller_invoices : reseller_id
    resellers {
        bigint id PK
        bigint user_id FK
        bigint tier_id FK
        bigint parent_id FK
        bigint admin_id FK
        varchar title
        varchar billing
        tinyint auto_tier
        longtext server_ids
        int max_services
        bigint max_volume_bytes
        tinyint can_have_bot
        tinyint can_have_sub
    }
    reseller_tiers {
        bigint id PK
        varchar name
        varchar emoji
        varchar color
        decimal discount_percent
        decimal commission_percent
        bigint min_sales
        int max_services
        tinyint is_active
    }
    reseller_requests {
        bigint id PK
        bigint bot_id FK
        bigint user_id FK
        longtext answers
        varchar status
        varchar reply
        bigint reviewed_by
    }
    reseller_invoices {
        bigint id PK
        bigint reseller_id FK
        varchar title
        bigint amount
        bigint paid_amount
        timestamp due_at
        timestamp paid_at
    }
```

<details><summary><code>resellers</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `user_id` | bigint(20) unsigned | → `users` حساب نماینده در ربات اصلی؛ کیف پول عمده همین حساب است |
| `tier_id` | bigint(20) unsigned، اختیاری | → `reseller_tiers` |
| `parent_id` | bigint(20) unsigned، اختیاری | → `resellers` |
| `admin_id` | bigint(20) unsigned، اختیاری | → `admins` ورود پنل نماینده |
| `title` | varchar(80) |  |
| `billing` | varchar(12) | prepaid یا postpaid |
| `auto_tier` | tinyint(1) |  |
| `server_ids` | longtext، اختیاری | خالی یعنی همه سرورها |
| `max_services` | int(10) unsigned، اختیاری |  |
| `max_volume_bytes` | bigint(20) unsigned، اختیاری |  |
| `can_have_bot` | tinyint(1) |  |
| `can_have_sub` | tinyint(1) |  |
| `note` | text، اختیاری |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>reseller_tiers</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `name` | varchar(60) |  |
| `emoji` | varchar(16)، اختیاری |  |
| `color` | varchar(9) |  |
| `discount_percent` | decimal(5,2) | تخفیف روی قیمت پایه |
| `commission_percent` | decimal(5,2) | پورسانت از فروش زیرنماینده |
| `min_sales` | bigint(20) unsigned | فروش ۳۰ روز برای ارتقای خودکار، تومان |
| `max_services` | int(10) unsigned، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>reseller_requests</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `user_id` | bigint(20) unsigned | → `users` |
| `answers` | longtext |  |
| `status` | varchar(12) |  |
| `reply` | varchar(500)، اختیاری |  |
| `reviewed_by` | bigint(20) unsigned، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>reseller_invoices</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `reseller_id` | bigint(20) unsigned | → `resellers` |
| `title` | varchar(120) |  |
| `amount` | bigint(20) unsigned |  |
| `paid_amount` | bigint(20) unsigned |  |
| `due_at` | timestamp، اختیاری |  |
| `paid_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

## بازاریابی

```mermaid
erDiagram
    bots |o--o{ broadcasts : bot_id
    bots |o--o{ campaigns : bot_id
    campaigns ||--o{ campaign_entries : campaign_id
    users ||--o{ campaign_entries : user_id
    bots ||--o{ tracking_links : bot_id
    broadcasts {
        bigint id PK
        bigint bot_id FK
        varchar title
        text body
        varchar media_type
        varchar media
        longtext buttons
        longtext filters
        smallint per_second
        tinyint pin
    }
    campaigns {
        bigint id PK
        bigint bot_id FK
        varchar name
        varchar type
        text description
        longtext config
        bigint budget
        bigint spent
        tinyint is_active
    }
    campaign_entries {
        bigint id PK
        bigint campaign_id FK
        bigint user_id FK
        varchar entry_key
        varchar result
        bigint amount
        tinyint prize_index
        tinyint is_winner
    }
    tracking_links {
        bigint id PK
        bigint bot_id FK
        varchar name
        varchar code
        bigint cost
        int clicks
        int joins
        tinyint is_active
    }
```

<details><summary><code>broadcasts</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `title` | varchar(100) |  |
| `body` | text |  |
| `media_type` | varchar(10)، اختیاری |  |
| `media` | varchar(300)، اختیاری |  |
| `buttons` | longtext، اختیاری |  |
| `filters` | longtext، اختیاری |  |
| `per_second` | smallint(5) unsigned |  |
| `pin` | tinyint(1) |  |
| `status` | varchar(12) | draft، scheduled، running، paused، done یا cancelled |
| `cursor` | bigint(20) unsigned | آخرین شناسه کاربر پردازش‌شده |
| `total` | int(10) unsigned |  |
| `sent` | int(10) unsigned |  |
| `failed` | int(10) unsigned |  |
| `blocked` | int(10) unsigned |  |
| `scheduled_at` | timestamp، اختیاری |  |
| `started_at` | timestamp، اختیاری |  |
| `finished_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>campaigns</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `name` | varchar(80) |  |
| `type` | varchar(20) | wheel، join_reward، lottery، cashback یا welcome |
| `description` | text، اختیاری |  |
| `config` | longtext |  |
| `budget` | bigint(20) unsigned، اختیاری | سقف کل جایزه، تومان |
| `spent` | bigint(20) unsigned |  |
| `is_active` | tinyint(1) |  |
| `active_from` | timestamp، اختیاری |  |
| `active_until` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>campaign_entries</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `campaign_id` | bigint(20) unsigned | → `campaigns` |
| `user_id` | bigint(20) unsigned | → `users` |
| `entry_key` | varchar(60) | کلید یکتا، مثلاً روز یا کانال |
| `result` | varchar(120)، اختیاری |  |
| `amount` | bigint(20) unsigned |  |
| `prize_index` | tinyint(3) unsigned، اختیاری | جای جایزه روی گردونه |
| `is_winner` | tinyint(1) |  |
| `created_at` | timestamp |  |

</details>

<details><summary><code>tracking_links</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `name` | varchar(80) |  |
| `code` | varchar(24) |  |
| `cost` | bigint(20) unsigned | هزینه تبلیغ، تومان |
| `clicks` | int(10) unsigned |  |
| `joins` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

## پشتیبانی و محتوا

```mermaid
erDiagram
    bots ||--o{ tickets : bot_id
    ticket_departments |o--o{ tickets : department_id
    services |o--o{ tickets : service_id
    users ||--o{ tickets : user_id
    tickets ||--o{ ticket_messages : ticket_id
    bots |o--o{ ticket_departments : bot_id
    ticket_departments |o--o{ canned_replies : department_id
    bots |o--o{ tutorials : bot_id
    bots |o--o{ faqs : bot_id
    tickets {
        bigint id PK
        bigint bot_id FK
        bigint user_id FK
        bigint department_id FK
        bigint service_id FK
        bigint assigned_to
        varchar subject
        varchar priority
        varchar status
        tinyint rating
        bigint admin_message_id
        timestamp last_reply_at
        timestamp closed_at
    }
    ticket_messages {
        bigint id PK
        bigint ticket_id FK
        varchar sender
        bigint admin_id
        varchar sender_name
        text body
        varchar file_type
        varchar file_id
        varchar file_path
        tinyint is_internal
    }
    ticket_departments {
        bigint id PK
        bigint bot_id FK
        varchar name
        varchar emoji
        tinyint is_active
    }
    canned_replies {
        bigint id PK
        bigint department_id FK
        varchar title
        text body
        tinyint is_active
    }
    tutorials {
        bigint id PK
        bigint bot_id FK
        varchar os
        varchar title
        text body
        varchar media_type
        varchar media
        longtext links
        tinyint is_active
    }
    faqs {
        bigint id PK
        bigint bot_id FK
        varchar question
        text answer
        tinyint is_active
    }
```

<details><summary><code>tickets</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned | → `bots` |
| `user_id` | bigint(20) unsigned | → `users` |
| `department_id` | bigint(20) unsigned، اختیاری | → `ticket_departments` |
| `service_id` | bigint(20) unsigned، اختیاری | → `services` |
| `assigned_to` | bigint(20) unsigned، اختیاری |  |
| `subject` | varchar(150) |  |
| `priority` | varchar(10) |  |
| `status` | varchar(12) | open، answered، waiting یا closed |
| `rating` | tinyint(3) unsigned، اختیاری |  |
| `admin_message_id` | bigint(20)، اختیاری |  |
| `last_reply_at` | timestamp، اختیاری |  |
| `closed_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>ticket_messages</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `ticket_id` | bigint(20) unsigned | → `tickets` |
| `sender` | varchar(10) | user، admin یا system |
| `admin_id` | bigint(20) unsigned، اختیاری |  |
| `sender_name` | varchar(100)، اختیاری |  |
| `body` | text، اختیاری |  |
| `file_type` | varchar(12)، اختیاری |  |
| `file_id` | varchar(300)، اختیاری |  |
| `file_path` | varchar(300)، اختیاری |  |
| `is_internal` | tinyint(1) | یادداشت داخلی تیم |
| `created_at` | timestamp |  |

</details>

<details><summary><code>ticket_departments</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `name` | varchar(60) |  |
| `emoji` | varchar(16)، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>canned_replies</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `department_id` | bigint(20) unsigned، اختیاری | → `ticket_departments` |
| `title` | varchar(80) |  |
| `body` | text |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>tutorials</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `os` | varchar(20) |  |
| `title` | varchar(120) |  |
| `body` | text، اختیاری |  |
| `media_type` | varchar(10)، اختیاری |  |
| `media` | varchar(300)، اختیاری |  |
| `links` | longtext، اختیاری |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>faqs</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | → `bots` |
| `question` | varchar(200) |  |
| `answer` | text |  |
| `sort` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

## اتصال به بیرون و سیستم

```mermaid
erDiagram
    webhook_endpoints ||--o{ webhook_deliveries : webhook_endpoint_id
    api_keys {
        bigint id PK
        varchar name
        varchar prefix
        char token_hash
        bigint bot_id
        bigint user_id
        longtext abilities
        longtext allowed_ips
        int rate_limit
    }
    webhook_endpoints {
        bigint id PK
        bigint bot_id
        varchar name
        varchar url
        text secret
        longtext events
        tinyint is_active
        int failures
    }
    webhook_deliveries {
        bigint id PK
        bigint webhook_endpoint_id FK
        char uuid
        varchar event
        longtext payload
        smallint status_code
        tinyint attempts
        text error
        timestamp delivered_at
    }
    backups {
        bigint id PK
        varchar file
        varchar type
        bigint size
        char checksum
        longtext meta
    }
    system_updates {
        bigint id PK
        varchar from_version
        varchar to_version
        varchar status
        varchar backup_file
        longtext log
    }
```

<details><summary><code>api_keys</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `name` | varchar(80) |  |
| `prefix` | varchar(12) |  |
| `token_hash` | char(64) |  |
| `bot_id` | bigint(20) unsigned، اختیاری | خالی یعنی همه ربات‌ها |
| `user_id` | bigint(20) unsigned، اختیاری | اگر پر باشد خرید از کیف پول همین نماینده کم می‌شود |
| `abilities` | longtext، اختیاری |  |
| `allowed_ips` | longtext، اختیاری |  |
| `rate_limit` | int(10) unsigned |  |
| `is_active` | tinyint(1) |  |
| `last_used_at` | timestamp، اختیاری |  |
| `expires_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>webhook_endpoints</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `bot_id` | bigint(20) unsigned، اختیاری | خالی یعنی همه ربات‌ها |
| `name` | varchar(80) |  |
| `url` | varchar(500) |  |
| `secret` | text |  |
| `events` | longtext |  |
| `is_active` | tinyint(1) |  |
| `failures` | int(10) unsigned |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |
| `deleted_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>webhook_deliveries</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `webhook_endpoint_id` | bigint(20) unsigned | → `webhook_endpoints` |
| `uuid` | char(36) |  |
| `event` | varchar(60) |  |
| `payload` | longtext |  |
| `status_code` | smallint(5) unsigned، اختیاری |  |
| `attempts` | tinyint(3) unsigned |  |
| `error` | text، اختیاری |  |
| `delivered_at` | timestamp، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>backups</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `file` | varchar(200) |  |
| `type` | varchar(20) |  |
| `size` | bigint(20) unsigned |  |
| `checksum` | char(64)، اختیاری |  |
| `meta` | longtext، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

<details><summary><code>system_updates</code></summary>

| ستون | نوع | توضیح |
|---|---|---|
| `id` | bigint(20) unsigned |  |
| `from_version` | varchar(30) |  |
| `to_version` | varchar(30) |  |
| `status` | varchar(20) |  |
| `backup_file` | varchar(200)، اختیاری |  |
| `log` | longtext، اختیاری |  |
| `created_at` | timestamp، اختیاری |  |
| `updated_at` | timestamp، اختیاری |  |

</details>

