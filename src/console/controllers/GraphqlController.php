<?php

namespace bensomething\rocket\console\controllers;

use bensomething\rocket\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use Throwable;
use yii\console\ExitCode;

/**
 * Sets up the GraphQL schema and token a front end reads content with.
 *
 * The schema is read-only: the sections in Rocket's settings, plus the assets, categories,
 * tags, global sets and Matrix blocks they link to.
 */
class GraphqlController extends Controller
{
    /**
     * @var bool Whether setup also creates a token.
     */
    public bool $token = true;

    /**
     * @inheritdoc
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'setup') {
            $options[] = 'token';
        }

        return $options;
    }

    /**
     * Creates the schema (or updates its scope) and a token, and prints the .env lines for Astro.
     */
    public function actionSetup(): int
    {
        $graphql = Plugin::getInstance()->getGraphql();

        try {
            $schema = $graphql->saveSchema();
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . PHP_EOL, Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout("Saved the “{$schema->name}” schema (" . count($schema->scope) . ' read scopes).' . PHP_EOL, Console::FG_GREEN);

        if (!$this->token) {
            return ExitCode::OK;
        }

        return $this->actionToken();
    }

    /**
     * Creates a token for the schema and prints the .env lines for Astro.
     */
    public function actionToken(): int
    {
        $graphql = Plugin::getInstance()->getGraphql();

        try {
            $token = $graphql->createToken();
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . PHP_EOL, Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Created the “{$token->name}” token. Add these to your Astro site’s .env file:" . PHP_EOL . PHP_EOL);
        $this->stdout('CRAFT_GRAPHQL_ENDPOINT=' . $graphql->getEndpointUrl() . PHP_EOL);
        $this->stdout('CRAFT_GRAPHQL_TOKEN=' . $token->accessToken . PHP_EOL);

        return ExitCode::OK;
    }
}
