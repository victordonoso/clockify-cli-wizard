<?php

declare(strict_types=1);

namespace MiLopez\ClockifyWizard\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

class JiraClient
{
    private Client $httpClient;

    private string $baseUrl;

    public function __construct(string $baseUrl, string $email, string $token)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->httpClient = new Client([
            'timeout' => 30,
            'auth' => [$email, $token],
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    public function getCurrentUser(): array
    {
        try {
            $response = $this->httpClient->get($this->baseUrl . '/rest/api/3/myself');

            return json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Failed to get current user: ' . $e->getMessage());
        }
    }

    public function getIssue(string $issueKey): array
    {
        try {
            $response = $this->httpClient->get(
                $this->baseUrl . "/rest/api/3/issue/{$issueKey}"
            );

            return json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            throw new RuntimeException("Failed to get issue {$issueKey}: " . $e->getMessage());
        }
    }

    public function getProjects(): array
    {
        try {
            $response = $this->httpClient->get($this->baseUrl . '/rest/api/3/project');

            return json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Failed to get projects: ' . $e->getMessage());
        }
    }

    public function getProject(string $projectKey): array
    {
        try {
            $response = $this->httpClient->get(
                $this->baseUrl . "/rest/api/3/project/{$projectKey}"
            );

            return json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            throw new RuntimeException("Failed to get project {$projectKey}: " . $e->getMessage());
        }
    }

    public function searchIssues(string $jql, int $maxResults = 50): array
    {
        try {
            $response = $this->httpClient->get(
                $this->baseUrl . '/rest/api/3/search',
                [
                    'query' => [
                        'jql' => $jql,
                        'maxResults' => $maxResults,
                        'fields' => 'summary,status,assignee,project,issuetype,priority',
                    ],
                ]
            );

            return json_decode($response->getBody()->getContents(), true);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Failed to search issues: ' . $e->getMessage());
        }
    }

    public function getActiveSprint(string $projectKey): ?array
    {
        try {
            $response = $this->httpClient->get($this->baseUrl . '/rest/agile/1.0/board', [
                'query' => [
                    'projectKeyOrId' => $projectKey,
                    'type' => 'scrum',
                    'maxResults' => 50,
                ],
            ]);

            $boards = json_decode($response->getBody()->getContents(), true);
            foreach (($boards['values'] ?? []) as $board) {
                $response = $this->httpClient->get($this->baseUrl . "/rest/agile/1.0/board/{$board['id']}/sprint", [
                    'query' => [
                        'state' => 'active',
                        'maxResults' => 50,
                    ],
                ]);

                $sprints = json_decode($response->getBody()->getContents(), true);
                if (!empty($sprints['values'])) {
                    return $sprints['values'][0];
                }
            }

            return null;
        } catch (GuzzleException $e) {
            throw new RuntimeException("Failed to get active sprint for {$projectKey}: " . $e->getMessage());
        }
    }

    public function getSprintIssues(int $sprintId): array
    {
        try {
            $issues = [];
            $startAt = 0;
            $maxResults = 100;

            do {
                $response = $this->httpClient->get($this->baseUrl . "/rest/agile/1.0/sprint/{$sprintId}/issue", [
                    'query' => [
                        'startAt' => $startAt,
                        'maxResults' => $maxResults,
                        'fields' => 'summary,status,issuetype',
                    ],
                ]);

                $data = json_decode($response->getBody()->getContents(), true);
                $pageIssues = $data['issues'] ?? [];
                $issues = array_merge($issues, $pageIssues);
                $startAt += count($pageIssues);
                $total = $data['total'] ?? $startAt;
            } while (count($pageIssues) > 0 && $startAt < $total);

            return $issues;
        } catch (GuzzleException $e) {
            throw new RuntimeException("Failed to get sprint issues for sprint {$sprintId}: " . $e->getMessage());
        }
    }

    public function getRecentIssues(int $maxResults = 20): array
    {
        $jql = 'assignee = currentUser() AND updated >= -7d ORDER BY updated DESC';

        return $this->searchIssues($jql, $maxResults);
    }

    public function getIssuesByProject(string $projectKey, int $maxResults = 50): array
    {
        $jql = "project = {$projectKey} AND assignee = currentUser() ORDER BY updated DESC";

        return $this->searchIssues($jql, $maxResults);
    }

    public function testConnection(): bool
    {
        try {
            $this->getCurrentUser();

            return true;
        } catch (RuntimeException $e) {
            return false;
        }
    }
}
