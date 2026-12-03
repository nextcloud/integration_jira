<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: CC0-1.0
-->
# Jira Nextcloud application

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/integration_jira)](https://api.reuse.software/info/github.com/nextcloud/integration_jira)

🟦 Jira integration provides a dashboard widget displaying your important notifications,
a unified search provider to search for issues, link previews for issues,
and Nextcloud notifications about recent activity related to your assigned issues.

## 🔧 Configuration

### User settings

The account configuration happens in the "Connected accounts" user settings section.

A link to the "Connected accounts" user settings section will be displayed in the widget for users who didn't configure a Jira account.

You can configure second Dashboard widget to display notifications only for selected projects available to your Jira account.

### Admin settings

There also is a "Connected accounts" **admin** settings section if you want to allow your Nextcloud users to use OAuth to authenticate to Jira Cloud.

### Audit log

When the **admin_audit** app is enabled, the app writes these actions to the audit log. On Nextcloud 36 and later, the operation is in the `data.operation` field of the entry.

| Operation | Written when |
|---|---|
| `integration_jira.account.connected` | A user connected a Jira account: with the "Connect to Jira Cloud" button (OAuth), or with the "Connect to this Jira instance" button (basic authentication, with a user name and a password or an API token). The entry names the account, and for basic authentication also the Jira address. |
| `integration_jira.account.disconnected` | A user disconnected their Jira account. |
| `integration_jira.admin_config.updated` | An admin changed a setting in the "Connected accounts" admin section. The value is written for "Restrict self hosted URL to" and "Enable link previews". For the client ID and the client secret, only the name of the setting is written. |

Passwords, tokens and secrets are never written to the audit log.

## 🛠️ State of maintenance

While there are some things that could be done to further improve this app, the app is currently maintained with **limited effort**. This means:

* The main functionality works for the majority of the use cases
* We will ensure that the app will continue to work like this for future releases and we will fix bugs that we classify as 'critical'
* We will not invest further development resources ourselves in advancing the app with new features
* We do review and enthusiastically welcome community PR's

We would be more than excited if you would like to collaborate with us. We will merge pull requests for new features and fixes. We also would love to welcome co-maintainers.

If you are a customer of Nextcloud and you have a strong business case for any development of this app, we will consider your wishes for our roadmap. Please contact your account manager to talk about the possibilities.
