<?php

declare(strict_types=1);

namespace App\Support\Scribe\Commands;

use cebe\openapi\Reader;
use cebe\openapi\ReferenceContext;
use cebe\openapi\spec\OpenApi;
use Exception;
use Illuminate\Console\Command;

class ValidateOpenApiCommand extends Command
{
    protected $signature = 'openapi:validate {file?}';

    protected $description = 'Validate OpenAPI specification file';

    public function handle(): int
    {
        $file = $this->argument('file') ?? storage_path('app/private/scribe-public/openapi.yaml');

        if (!file_exists($file)) {
            $this->error("File not found: {$file}");

            return self::FAILURE;
        }

        $this->info("Validating: {$file}");

        try {
            $openapi = Reader::readFromYamlFile(
                $file,
                OpenApi::class,
                ReferenceContext::RESOLVE_MODE_ALL
            );

            $errors = $openapi->getErrors();

            if ($errors === []) {
                $this->info('OpenAPI specification is valid');

                return self::SUCCESS;
            }

            $this->error('OpenAPI specification has errors:');
            foreach ($errors as $error) {
                $this->line("  - {$error}");
            }

            return self::FAILURE;
        } catch (Exception $e) {
            $this->error('Failed to parse OpenAPI specification:');
            $this->line("  {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
