<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** خطای قابل نمایش به کاربر؛ متن آن همیشه فارسی و قابل فهم است. */
class ShopException extends RuntimeException {}
