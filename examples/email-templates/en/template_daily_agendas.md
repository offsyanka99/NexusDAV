Subject: Your agenda, {{name}}
# Hello, {{name}}

{{#events}}
## Events
{{/events}}
{{#events}}
- {{day}}, {{time}}: {{title}}
{{/events}}
{{#tasks}}
## Overdue tasks
{{/tasks}}
{{#tasks}}
- {{title}} (due {{due}})
{{/tasks}}
