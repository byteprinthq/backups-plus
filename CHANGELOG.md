# Changelog

## 1.0.1

- A backup that is tried again says so, with the reason and which attempt it is

## 1.0.0

- First version: encrypted backups that only store what changed, plans, rules, restore of files, folders, everything and databases, storages on the node, S3 and SFTP, a second storage, checks with a trial, an overview and mails
- Backups with something missing are "incomplete" and never count as good; nothing is overwritten or deleted that the safety backup does not hold without asking; new rules show what they delete, ask and wait until the next morning; every node has a folder and a key of its own; databases are encrypted before they reach the server's folder
- With Zrzur Bot, people get what happens to their backups in Zrzur, and the administrator can send it to a channel
- The minute's work starts nothing while nothing is due; a missing table or column is said once and never stops the panel
- A storage that answers slowly is tried again for up to fifteen minutes before it is called wrong; when a storage is gone, cannot be reached or has other keys, the second storage takes the backup
- Servers with tens of thousands of files in one folder do not fill the memory of the panel's queue
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
