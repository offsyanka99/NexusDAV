<?php

namespace App\Services\Agents;

/**
 * The tools an agent session may see and call: those of the switched-on
 * apps, within the token's scopes, and no writing tool for a read-only
 * token.
 */
final class AgentTools
{
    public function __construct(
        private CalendarTools $calendars,
        private TaskTools $tasks,
        private NoteTools $notes,
        private ContactTools $contacts,
        private FileTools $files,
    ) {}

    /**
     * @return array<string, AgentTool>
     */
    public function available(AgentSession $session): array
    {
        $groups = [
            [['caldav'], $this->calendars],
            [['caldav', 'tasks'], $this->tasks],
            [['caldav', 'notes'], $this->notes],
            [['carddav'], $this->contacts],
            [['files'], $this->files],
        ];
        $available = [];

        foreach ($groups as [$switches, $group]) {
            foreach ($switches as $switch) {
                if (! filter_var(config('nexusdav.features.'.$switch), FILTER_VALIDATE_BOOLEAN)) {
                    continue 2;
                }
            }

            foreach ($group->tools() as $tool) {
                if (! $session->can($tool->scope) || ($tool->writes && $session->readOnly)) {
                    continue;
                }

                $available[$tool->name] = $tool;
            }
        }

        return $available;
    }
}
