<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Panel\Guide;
use App\Panel\Navigation;
use ReflectionClass;
use Tests\TestCase;

/** هر بخش منوی پنل باید راهنما داشته باشد، و راهنما نباید کلید اضافه‌ای داشته باشد. */
final class GuideCoverageTest extends TestCase
{
    public function test_every_navigation_key_has_a_guide_entry(): void
    {
        $tree = (new ReflectionClass(Navigation::class))->getConstant('TREE');
        $keys = [];
        foreach ($tree as $group) {
            foreach ($group['items'] as $item) {
                // منابع (رکورد‌ها) به‌صورت رشته آمده‌اند، بقیه آرایه‌ی [مسیر، عنوان، ...]
                $keys[] = is_string($item) ? $item : ($item[0] ?: 'home');
            }
        }

        $guide = array_keys(Guide::sections());
        $this->assertSame([], array_values(array_diff($keys, $guide)), 'بخش‌های منو بدون راهنما');
        $this->assertSame([], array_values(array_diff($guide, array_merge($keys, ['help']))), 'راهنمای اضافه بدون بخش منو');
    }

    public function test_every_guide_entry_is_complete(): void
    {
        foreach (Guide::sections() as $key => $section) {
            $this->assertNotSame('', $section['summary'], $key);
            $this->assertNotEmpty($section['steps'], $key);
        }
    }
}
