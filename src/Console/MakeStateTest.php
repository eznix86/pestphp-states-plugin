<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

final class MakeStateTest extends Command
{
    protected $signature = 'make:state-test {name : The test name, for example CheckoutTest} {--subject= : The class to explore, for example App\\Services\\Checkout} {--force : Overwrite the file if it exists}';

    protected $description = 'Create a state exploration test in tests/States';

    public function handle(Filesystem $files): int
    {
        $argument = $this->argument('name');
        $name = Str::studly(is_string($argument) ? $argument : 'State');
        $name = Str::endsWith($name, 'Test') ? $name : $name.'Test';
        $path = base_path('tests/States/'.$name.'.php');

        if ($files->exists($path) && ! (bool) $this->option('force')) {
            $this->components->error(sprintf('tests/States/%s.php already exists. Use --force to overwrite it.', $name));

            return self::FAILURE;
        }

        $files->ensureDirectoryExists(dirname($path));
        $option = $this->option('subject');
        $class = ltrim(is_string($option) && $option !== '' ? $option : 'App\\'.Str::beforeLast($name, 'Test'), '\\');

        $files->put($path, str_replace(
            ['{{ class }}', '{{ subject }}'],
            [$class, class_basename($class)],
            $files->get(__DIR__.'/../../stubs/state-test.stub'),
        ));

        $this->components->info(sprintf('tests/States/%s.php created.', $name));

        return self::SUCCESS;
    }
}
