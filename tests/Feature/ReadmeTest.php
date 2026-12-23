<?php

namespace Jiannei\LaravelHttp\Tests\Feature;

use Jiannei\LaravelHttp\Support\Facades\Http;
use Jiannei\LaravelHttp\Tests\TestCase;

class ReadmeTest extends TestCase
{
    public function testExamplesAreIdenticalAndRunInFreshApplications()
    {
        $examples = $this->examples('README.md');
        $this->assertSame($examples, $this->examples('README-EN.md'));
        $this->assertCount(3, $examples);

        foreach ($examples as $index => $example) {
            $this->withApplication(function () use ($example, $index) {
                $file = tempnam(sys_get_temp_dir(), 'laravel-http-example-');
                try {
                    file_put_contents($file, "<?php\n".$example);
                    require $file;
                    Http::assertSentCount($index === 2 ? 2 : 1);
                    if ($index === 1) {
                        $this->assertNull($user);
                    } elseif ($index === 2) {
                        $this->assertSame([['id' => 42]], $users);
                    }
                } finally {
                    unlink($file);
                }
            });
        }
    }

    private function examples($file)
    {
        preg_match_all('/```php\R(.*?)```/s', file_get_contents(__DIR__.'/../../'.$file), $matches);

        return $matches[1];
    }
}
