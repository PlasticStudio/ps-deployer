<?php

namespace Deployer;

use Deployer\Host\Localhost;
use Deployer\Task\Context;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\EventDispatcher\EventDispatcher;

// Deployer can be launched from a theme directory and uses its own PHAR
// autoloader, so load the project's Composer dependencies explicitly.
$projectPath = getcwd();
while (!is_file($projectPath . '/deploy.php') && dirname($projectPath) !== $projectPath) {
    $projectPath = dirname($projectPath);
}
require_once $projectPath . '/vendor/autoload.php';

// Register after Deployer creates its built-in commands. A login without a
// remote command lets SiteHost provide its normal shell and terminal setup.
$dispatcher = new EventDispatcher();
$dispatcher->addListener(ConsoleEvents::COMMAND, function (ConsoleCommandEvent $event) {
    if ($event->getCommand()->getName() !== 'ssh') {
        return;
    }

    $event->getCommand()->setCode(function (InputInterface $input, OutputInterface $output): int {
        $deployer = Deployer::get();
        $hostname = $input->getArgument('hostname');

        if (!$hostname) {
            $aliases = [];
            foreach ($deployer->hosts as $host) {
                if (!$host instanceof Localhost) {
                    $aliases[] = $host->getAlias();
                }
            }

            if (!$aliases) {
                $output->writeln('No remote hosts.');
                return 2;
            }

            $hostname = count($aliases) === 1 ? $aliases[0] : $deployer->getHelper('question')->ask(
                $input,
                $output,
                new ChoiceQuestion('Select host:', $aliases)
            );
        }

        $host = $deployer->hosts->get($hostname);
        Context::push(new Context($host));
        $multiplexing = $host->getSshMultiplexing();
        try {
            $host->setSshMultiplexing(false);
            $options = $host->connectionOptionsString();
            $connection = escapeshellarg($host->connectionString());
            passthru("ssh $options $connection", $exitCode);
            return $exitCode;
        } finally {
            $host->setSshMultiplexing($multiplexing);
            Context::pop();
        }
    });
});
Deployer::get()->getConsole()->setDispatcher($dispatcher);
