<?php

declare(strict_types=1);

namespace MiLopez\ClockifyWizard\Commands;

use MiLopez\ClockifyWizard\Client\ClockifyClient;
use MiLopez\ClockifyWizard\Client\JiraClient;
use MiLopez\ClockifyWizard\Config\ConfigManager;
use MiLopez\ClockifyWizard\Helper\ConsoleHelper;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'mirror-audit',
    description: 'Audit Jira issues against Clockify task mirrors and optionally create missing mirrors',
    aliases: ['mirrors']
)]
class MirrorAuditCommand extends Command
{
    private const DEFAULT_KEY_REGEX = '/^([^\s]*\-[0-9]+)/';

    private ConfigManager $configManager;

    public function __construct()
    {
        parent::__construct();
        $this->configManager = new ConfigManager();
    }

    protected function configure(): void
    {
        $this
            ->addOption('jira-project', null, InputOption::VALUE_REQUIRED, 'Jira project key, e.g. PROJ')
            ->addOption('clockify-project', null, InputOption::VALUE_REQUIRED, 'Clockify project ID or exact/partial name')
            ->addOption('sprint', null, InputOption::VALUE_REQUIRED, 'Jira sprint ID or "active"', 'active')
            ->addOption('key-regex', null, InputOption::VALUE_REQUIRED, 'Regex used to extract Jira key from Clockify task names', self::DEFAULT_KEY_REGEX)
            ->addOption('output-dir', null, InputOption::VALUE_REQUIRED, 'Directory for CSV/JSON reports', getcwd())
            ->addOption('create-missing', null, InputOption::VALUE_NONE, 'Create missing Clockify tasks')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be created without creating tasks')
            ->setHelp('
Audit Jira issues against Clockify task mirrors.

Examples:
  clockify-wizard mirror-audit --jira-project=PROJ --clockify-project="Project Name"
  clockify-wizard mirror-audit --jira-project=PROJ --clockify-project=abc123 --create-missing
  clockify-wizard mirror-audit --jira-project=PROJ --clockify-project="Project Name" --sprint=123 --output-dir=reports

Task names are generated as:
  JIRA-123 Jira issue summary
            ');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $jiraProjectKey = strtoupper((string) $input->getOption('jira-project'));
            $clockifyProjectFilter = (string) $input->getOption('clockify-project');
            if ($jiraProjectKey === '' || $clockifyProjectFilter === '') {
                throw new RuntimeException('--jira-project and --clockify-project are required');
            }

            [$clockifyClient, $jiraClient] = $this->initializeClients();
            $clockifyProject = $this->resolveClockifyProject($clockifyClient, $clockifyProjectFilter);
            $sprint = $this->resolveSprint($jiraClient, $jiraProjectKey, (string) $input->getOption('sprint'));
            $keyRegex = $this->normalizeRegex((string) $input->getOption('key-regex'));
            $outputDir = (string) $input->getOption('output-dir');
            $createMissing = (bool) $input->getOption('create-missing');
            $dryRun = (bool) $input->getOption('dry-run');

            ConsoleHelper::displayHeader($output, 'Clockify/Jira Mirror Audit');

            $clockifyTasks = $clockifyClient->getTasks($clockifyProject['id']);
            $jiraIssues = $jiraClient->getSprintIssues((int) $sprint['id']);
            $result = $this->buildAudit(
                $clockifyTasks,
                $jiraIssues,
                $keyRegex,
                rtrim($this->configManager->getJiraConfig()['url'], '/')
            );

            $created = [];
            if ($createMissing || $dryRun) {
                foreach ($result['missing'] as $issue) {
                    $taskName = "{$issue['jira_task_id']} {$issue['summary']}";
                    if ($dryRun) {
                        $created[] = ['jira_task_id' => $issue['jira_task_id'], 'task_name' => $taskName, 'task_id' => null];
                        continue;
                    }

                    $task = $clockifyClient->createTask($clockifyProject['id'], $taskName, 'ACTIVE');
                    $created[] = ['jira_task_id' => $issue['jira_task_id'], 'task_name' => $task['name'], 'task_id' => $task['id']];
                }
            }

            $paths = $this->writeReports($outputDir, $jiraProjectKey, $result, $created, [
                'clockify_project' => $clockifyProject,
                'jira_project' => $jiraProjectKey,
                'jira_sprint' => $sprint,
                'clockify_task_count' => count($clockifyTasks),
                'jira_sprint_issue_count' => count($jiraIssues),
                'missing_clockify_task_count' => count($result['missing']),
                'created_clockify_task_count' => count($created),
                'dry_run' => $dryRun,
            ]);

            $output->writeln("Clockify project: {$clockifyProject['name']} ({$clockifyProject['id']})");
            $output->writeln("Jira sprint: {$sprint['name']} ({$sprint['id']})");
            $output->writeln('Clockify tasks: ' . count($clockifyTasks));
            $output->writeln('Jira sprint issues: ' . count($jiraIssues));
            $output->writeln('Missing Clockify mirrors: ' . count($result['missing']));
            $output->writeln(($dryRun ? 'Would create' : 'Created') . ' Clockify mirrors: ' . count($created));
            $output->writeln("Mapping CSV: {$paths['mapping']}");
            $output->writeln("Missing CSV: {$paths['missing']}");
            $output->writeln("Summary JSON: {$paths['summary']}");

            return Command::SUCCESS;
        } catch (RuntimeException $e) {
            ConsoleHelper::displayError($output, $e->getMessage());

            return Command::FAILURE;
        }
    }

    private function initializeClients(): array
    {
        if (!$this->configManager->hasJiraConfig()) {
            throw new RuntimeException('Jira integration is not configured. Run: clockify-wizard configure');
        }

        $clockifyConfig = $this->configManager->getClockifyConfig();
        $clockifyApiKey = $clockifyConfig['api_key'] ?: (getenv('CLOCKIFY_API_KEY') ?: '');
        $clockifyWorkspaceId = $clockifyConfig['workspace_id'] ?: (getenv('CLOCKIFY_WORKSPACE_ID') ?: '');
        if ($clockifyApiKey === '' || $clockifyWorkspaceId === '') {
            throw new RuntimeException('Clockify is not configured. Run: clockify-wizard configure or set CLOCKIFY_API_KEY and CLOCKIFY_WORKSPACE_ID.');
        }

        $jiraConfig = $this->configManager->getJiraConfig();

        return [
            new ClockifyClient($clockifyApiKey, $clockifyWorkspaceId),
            new JiraClient($jiraConfig['url'], $jiraConfig['email'], $jiraConfig['token']),
        ];
    }

    private function resolveClockifyProject(ClockifyClient $clockifyClient, string $projectFilter): array
    {
        $matches = [];
        foreach ($clockifyClient->getProjects() as $project) {
            if ($project['id'] === $projectFilter || strcasecmp($project['name'], $projectFilter) === 0) {
                return $project;
            }

            if (stripos($project['name'], $projectFilter) !== false) {
                $matches[] = $project;
            }
        }

        if (count($matches) === 1) {
            return $matches[0];
        }

        if ($matches !== []) {
            $names = array_map(static fn (array $project): string => $project['name'] . ' (' . $project['id'] . ')', $matches);
            throw new RuntimeException('Clockify project is ambiguous. Matches: ' . implode(', ', $names));
        }

        throw new RuntimeException("Clockify project not found: {$projectFilter}");
    }

    private function resolveSprint(JiraClient $jiraClient, string $jiraProjectKey, string $sprintOption): array
    {
        if ($sprintOption === 'active') {
            $sprint = $jiraClient->getActiveSprint($jiraProjectKey);
            if (!$sprint) {
                throw new RuntimeException("No active Jira sprint found for {$jiraProjectKey}");
            }

            return $sprint;
        }

        if (!ctype_digit($sprintOption)) {
            throw new RuntimeException('--sprint must be "active" or a numeric sprint ID');
        }

        return ['id' => (int) $sprintOption, 'name' => "Sprint {$sprintOption}", 'state' => 'unknown'];
    }

    private function buildAudit(array $clockifyTasks, array $jiraIssues, string $keyRegex, string $jiraBaseUrl): array
    {
        $jiraByKey = [];
        foreach ($jiraIssues as $issue) {
            $jiraByKey[strtoupper($issue['key'])] = $issue;
        }

        $clockifyKeys = [];
        $mapping = [];
        foreach ($clockifyTasks as $task) {
            $jiraKey = '';
            if (preg_match($keyRegex, $task['name'], $matches) === 1) {
                $jiraKey = strtoupper($matches[1]);
                $clockifyKeys[$jiraKey] = true;
            }

            $mapping[] = [
                'clockify_task_name' => $task['name'],
                'jira_task_id' => $jiraKey,
                'jira_task_url' => $jiraKey !== '' ? "{$jiraBaseUrl}/browse/{$jiraKey}" : '',
            ];
        }

        usort($mapping, static fn (array $a, array $b): int => strcmp($a['clockify_task_name'], $b['clockify_task_name']));

        $missing = [];
        foreach ($jiraByKey as $key => $issue) {
            if (!isset($clockifyKeys[$key])) {
                $missing[] = [
                    'jira_task_id' => $key,
                    'summary' => $issue['fields']['summary'] ?? '',
                    'issue_type' => $issue['fields']['issuetype']['name'] ?? '',
                    'status' => $issue['fields']['status']['name'] ?? '',
                    'jira_task_url' => "{$jiraBaseUrl}/browse/{$key}",
                ];
            }
        }

        usort($missing, static fn (array $a, array $b): int => strcmp($a['jira_task_id'], $b['jira_task_id']));

        return ['mapping' => $mapping, 'missing' => $missing];
    }

    private function writeReports(string $outputDir, string $jiraProjectKey, array $result, array $created, array $summary): array
    {
        if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true) && !is_dir($outputDir)) {
            throw new RuntimeException("Cannot create output directory {$outputDir}");
        }

        $prefix = strtolower($jiraProjectKey) . '-clockify-jira';
        $mappingPath = rtrim($outputDir, "/\\") . DIRECTORY_SEPARATOR . "{$prefix}-task-map.csv";
        $missingPath = rtrim($outputDir, "/\\") . DIRECTORY_SEPARATOR . "{$prefix}-missing-current-sprint.csv";
        $summaryPath = rtrim($outputDir, "/\\") . DIRECTORY_SEPARATOR . "{$prefix}-sync-summary.json";

        $mappingHandle = fopen($mappingPath, 'w');
        fputcsv($mappingHandle, ['Clockify task name', 'Jira task ID', 'Jira task URL']);
        foreach ($result['mapping'] as $row) {
            fputcsv($mappingHandle, [$row['clockify_task_name'], $row['jira_task_id'], $row['jira_task_url']]);
        }
        fclose($mappingHandle);

        $missingHandle = fopen($missingPath, 'w');
        fputcsv($missingHandle, ['Jira task ID', 'Summary', 'Issue type', 'Status', 'Jira task URL']);
        foreach ($result['missing'] as $issue) {
            fputcsv($missingHandle, [$issue['jira_task_id'], $issue['summary'], $issue['issue_type'], $issue['status'], $issue['jira_task_url']]);
        }
        fclose($missingHandle);

        file_put_contents($summaryPath, json_encode($summary + [
            'generated_at' => date('c'),
            'created_clockify_tasks' => $created,
            'mapping_csv' => $mappingPath,
            'missing_csv' => $missingPath,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ['mapping' => $mappingPath, 'missing' => $missingPath, 'summary' => $summaryPath];
    }

    private function normalizeRegex(string $regex): string
    {
        if ($regex === '') {
            return self::DEFAULT_KEY_REGEX;
        }

        return $regex[0] === '/' ? $regex : '/' . str_replace('/', '\/', $regex) . '/';
    }
}
