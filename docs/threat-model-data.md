# Threat model for brain data

Brain content comes from people, agents and imported repositories. A report that names private work can contain sensitive data even when it contains no attachments. Queued gap notices and stored notification responses check the same owner perimeter as the review page. Source sync and API key expiry notices use the source and key access rules. Freeze notices carry no reason text. Remote Markdown images require an explicit click. The browser only requests inline images from the application’s brain asset route.

Client exports can contain an entire client’s index, revisions and protected attachments. The web export and download require identity confirmation. Export creation checks the full export perimeter, and downloads require the owning organisation's access. Client erasure also requires a typed company name and an export whose content matches the data about to be removed. The private files disk holds each managed copy for seven days after export or erasure, whichever comes later. Operators control any copies downloaded or written to an explicit command-line destination.

Deleting an account removes passkeys and invitation records addressed to the person and clears usage IPs from their API keys. Audit history preserves evidence of actions while removing identifying fields. The daily purge treats general and security activity separately.

Deleting a source also requires identity confirmation. Review and Explorer pages bound the number of records returned per request. AI provider errors stay in server reporting and failed embedding attempts use the queue's retry policy.
