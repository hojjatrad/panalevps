<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Telegram\BotRouter;
use Illuminate\Support\Arr;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use ReflectionObject;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** هر متن و هر دکمه‌ای که کد استفاده می‌کند باید واقعاً وجود داشته باشد. */
final class BotTextKeysTest extends TestCase
{
    public function test_every_text_key_used_in_code_exists(): void
    {
        $texts = Arr::dot(require lang_path('fa/bot.php'));
        $missing = [];
        foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('modules')]) as $file) {
            // نشانه کلید متن: 'بخش.نام' داخل bt(...)؛ کلیدهای شرطی هم با همین الگو پیدا می‌شوند
            preg_match_all("/\\bbt\\((?:[^()']|'(?:[^']*)'|\\([^()]*\\))*?'([a-z]+\\.[a-z_]+)'/", $file->getContents(), $m);
            foreach (preg_split('/\\bbt\\(/', $file->getContents()) ?: [] as $i => $chunk) {
                if ($i > 0 && preg_match("/^'([a-z]+\\.[a-z_]+)'/", $chunk, $k) === 1) {
                    $m[1][] = $k[1];
                }
                if ($i > 0 && preg_match("/^[^,;\\n]*\\? '([a-z]+\\.[a-z_]+)' : '([a-z]+\\.[a-z_]+)'/", $chunk, $k) === 1) {
                    array_push($m[1], $k[1], $k[2]);
                }
            }
            foreach (array_unique($m[1]) as $key) {
                if (! isset($texts[$key]) && ! in_array($key, ['general.maintenance', 'services.renew_mode'], true)) {
                    $missing[] = $file->getFilename().': '.$key;
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_dynamic_keys_exist(): void
    {
        $texts = Arr::dot(require lang_path('fa/bot.php'));
        foreach (['delivery.renew', 'delivery.volume', 'delivery.days', 'delivery.location', 'notice.limited', 'notice.expired', 'notice.started', 'service.ask_volume', 'service.ask_days', 'units.gb', 'units.unlimited'] as $key) {
            $this->assertArrayHasKey($key, $texts);
        }
    }

    public function test_every_button_verb_is_routed(): void
    {
        $router = $this->app->make(BotRouter::class);
        $missing = [];
        foreach (Finder::create()->files()->name('*.php')->in(app_path()) as $file) {
            foreach ($this->buttonVerbs($file->getContents()) as $verb) {
                if ($router->findCallback($verb) === null && ! in_array($verb, ['captcha', 'join'], true)) { // این دو را دروازه ورود پیش از مسیریاب پاسخ می‌دهد
                    $missing[] = $file->getFilename().': '.$verb;
                }
            }
        }
        $this->assertGreaterThan(70, $this->verbs);
        $this->assertSame([], $missing);
        foreach ($router->actions() as $key => $action) {
            $this->assertNotNull($router->findCallback(explode(':', $action['callback'])[0]), $key);
        }
    }

    public function test_every_route_points_to_a_real_method_and_state_is_handled(): void
    {
        $router = $this->app->make(BotRouter::class);
        $reflection = new ReflectionObject($router);
        foreach (['callbacks', 'states', 'commands'] as $property) {
            foreach ($reflection->getProperty($property)->getValue($router) as $name => [$class, $method]) {
                $this->assertTrue(method_exists($class, $method), "{$property}.{$name} → {$class}::{$method}");
            }
        }
        foreach (Finder::create()->files()->name('*.php')->in(app_path('Telegram')) as $file) {
            preg_match_all("/->ask\\('([a-z_]+)'/", $file->getContents(), $m);
            foreach ($m[1] as $state) {
                $this->assertNotNull($router->findState($state), $file->getFilename().': '.$state);
            }
        }
    }

    public function test_texts_have_balanced_html_and_known_tags(): void
    {
        foreach (Arr::dot(require lang_path('fa/bot.php')) as $key => $text) {
            preg_match_all('#<(/?)([a-z-]+)[^>]*>#', (string) $text, $tags, PREG_SET_ORDER);
            $stack = [];
            foreach ($tags as [, $close, $tag]) {
                $this->assertContains($tag, ['b', 'i', 'u', 's', 'code', 'pre', 'a', 'blockquote', 'tg-spoiler'], $key);
                $close === '' ? $stack[] = $tag : $this->assertSame($tag, array_pop($stack), $key);
            }
            $this->assertSame([], $stack, $key);
        }
    }

    /** کلید تکراری در آرایه PHP بی‌صدا مقدار قبلی را پاک می‌کند؛ یک بار هشدار رسید تکراری همین‌طور گم شده بود. */
    public function test_no_text_key_is_defined_twice(): void
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            /** @var list<string> */
            public array $duplicates = [];

            public function enterNode(Node $node): null
            {
                if ($node instanceof Node\Expr\Array_) {
                    $keys = array_map(fn (Node\ArrayItem $i): string => $i->key instanceof Node\Scalar\String_ ? $i->key->value : spl_object_hash($i), $node->items);
                    array_push($this->duplicates, ...array_keys(array_filter(array_count_values($keys), fn (int $n): bool => $n > 1)));
                }

                return null;
            }
        };
        $traverser = new NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse((string) file_get_contents(lang_path('fa/bot.php'))) ?? []);
        $this->assertSame([], $visitor->duplicates);
    }

    private int $verbs = 0;

    /**
     * آرگومان دوم هر Btn::cb(...) با توکنایزر خوانده می‌شود.
     *
     * @return list<string>
     */
    private function buttonVerbs(string $code): array
    {
        $tokens = token_get_all($code);
        $found = [];
        for ($i = 0, $n = count($tokens); $i < $n - 3; $i++) {
            if (! is_array($tokens[$i]) || $tokens[$i][1] !== 'Btn' || ($tokens[$i + 2][1] ?? '') !== 'cb') {
                continue;
            }
            $depth = $argument = 0;
            for ($j = $i + 3; $j < $n; $j++) {
                $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                $depth += in_array($text, ['(', '[', '{', '{$', '${'], true) ? 1 : (in_array($text, [')', ']', '}'], true) ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
                if ($text === ',' && $depth === 1) {
                    $argument++;
                } elseif ($argument === 1 && $tokens[$j - 1] !== '[' && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && preg_match('/^[\'"]?([a-z][a-z.]*)(?::|[\'"]$|$)/', $text, $m) === 1) {
                    $found[] = $m[1];
                }
            }
        }
        $this->verbs += count(array_unique($found));

        return array_values(array_unique($found));
    }
}
