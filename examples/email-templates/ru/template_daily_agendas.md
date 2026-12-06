Subject: Ваша повестка, {{name}}
# Здравствуйте, {{name}}

{{#events}}
## События
{{/events}}
{{#events}}
- {{day}}, {{time}}: {{title}}
{{/events}}
{{#tasks}}
## Просроченные задачи
{{/tasks}}
{{#tasks}}
- {{title}} (срок: {{due}})
{{/tasks}}
