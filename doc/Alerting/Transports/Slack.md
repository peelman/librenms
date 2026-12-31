## Slack

The Slack transport can connect to Slack in two ways. Select one with the
**Connection** option of the transport.

| | Incoming webhook | Slack app |
| --- | --- | --- |
| Send alerts to a channel | Yes | Yes |
| Update the message when the alert changes or recovers | No | Yes |
| Acknowledge, unacknowledge and add notes from Slack | No | Yes |
| Extra service on the LibreNMS server | No | Yes, for the buttons |

Slack never connects to LibreNMS. In both cases LibreNMS makes outbound HTTPS
connections only, so your LibreNMS server can stay behind a firewall.

### Message format

LibreNMS removes the simple HTML tags from the message.

The alert template can make use of
[Slack markdown](https://docs.slack.dev/messaging/formatting-message-text/).
The Slack markdown dialect marks a custom link with HTML angle
brackets, but LibreNMS removes them. For a custom link in an alert, use
the bracket and parenthesis markdown syntax. For example, a Slack link
is normally:

`<https://www.example.com|My Link>`

In your alert template, use this format:

`[My Link](https://www.example.com)`

### Incoming webhook

LibreNMS sends the alert message to your Slack
[incoming webhook](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/)
with a POST request. To use several webhooks, create a transport for each
one. Only the URL is necessary.

**Example:**

| Config | Example |
| ------ | ------- |
| Connection | Incoming webhook |
| Webhook URL | <https://slack.com/url/somehook> |
| Channel | network-alerts |
| Author Name | LibreNMS Bot |
| Icon | `:scream:` |

### Slack app

With an app, each alert has one message in the channel:

- When the alert changes, is sent again or recovers, LibreNMS updates the
  message and adds a reply that is also shown in the channel.
- **Acknowledge** opens a dialog for a note and the *until alert clears* option.
- **Unacknowledge** makes the alert active again.
- **Add note** adds text to the notes of the alert.

LibreNMS also puts acknowledgements and notes in the thread of the message, so
that everyone in the channel can see them.

If a rule sends one notification for each fault, each fault has its own
message, and the buttons only change that fault.

#### 1. Create the Slack app

You need permission to install apps in your Slack workspace.

1. Go to <https://api.slack.com/apps>, click **Create New App** and select
   **From a manifest**.
2. Select your workspace.
3. Select the **JSON** tab, replace its content with this manifest, and create
   the app:

    ```json
    {
        "display_information": {
            "name": "LibreNMS",
            "description": "Alerts from LibreNMS"
        },
        "features": {
            "bot_user": {
                "display_name": "LibreNMS",
                "always_online": true
            }
        },
        "oauth_config": {
            "scopes": {
                "bot": [
                    "chat:write",
                    "chat:write.public",
                    "chat:write.customize",
                    "users:read",
                    "users:read.email"
                ]
            }
        },
        "settings": {
            "interactivity": {
                "is_enabled": true
            },
            "socket_mode_enabled": true,
            "org_deploy_enabled": false,
            "token_rotation_enabled": false
        }
    }
    ```

4. Under **Basic Information > App-Level Tokens**, click **Generate Token and
   Scopes**. Add the scope `connections:write` and generate the token. Copy it.
   It starts with `xapp-`.
5. Under **Install App**, install the app in your workspace. Copy the **Bot User
   OAuth Token**. It starts with `xoxb-`.

The app uses the scopes for this:

| Scope | Use |
| --- | --- |
| `chat:write` | Send and update alert messages |
| `chat:write.public` | Send to public channels without an invitation |
| `chat:write.customize` | Use the **Icon** option of the transport |
| `users:read`, `users:read.email` | Find the LibreNMS user of the person who clicks a button |
| `connections:write` (app-level token) | Receive button clicks over an outbound connection |

#### Change an existing Slack app

If you already have an app for the incoming webhook, you can add the same
features to it. The webhook continues to work.

1. Open the app at <https://api.slack.com/apps>.
2. Under **Socket Mode**, turn on **Enable Socket Mode**. Slack asks you to
   generate an app-level token with the scope `connections:write`. Copy it.
3. Under **Interactivity & Shortcuts**, turn on **Interactivity**. A request URL
   is not necessary with Socket Mode.
4. Under **OAuth & Permissions > Bot Token Scopes**, add the bot scopes from the
   table above.
5. Under **Install App**, install the app again to apply the new scopes, and copy
   the **Bot User OAuth Token**.

!!! warning
    Do not turn on Socket Mode for an app that another service uses with a
    request URL. Slack then sends the events of that app to LibreNMS instead.

#### 2. Create the transport

| Config | Example |
| ------ | ------- |
| Connection | Slack app |
| Bot Token | `xoxb-...` |
| App Token | `xapp-...` |
| Channel | network-alerts |
| Author Name | LibreNMS Bot |
| Icon | `:scream:` |

For a private channel, first invite the app to the channel with
`/invite @LibreNMS`.

You can use the same app for several transports, for example to send to
different channels.

The **App Token** is optional. Without it, LibreNMS sends and updates the
messages, but they have no buttons and you can skip the next steps.

#### 3. Start the listener

The listener keeps a connection open to Slack to receive the button clicks. Run
it on one server that has the LibreNMS database configuration. One listener is
enough for all Slack transports. If you run it on more servers, Slack sends each
click to only one of them.

```bash
sudo cp /opt/librenms/dist/librenms-slack.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now librenms-slack.service
```

The listener loads new or changed Slack transports within a minute. It restarts
after a LibreNMS update.

It must be able to connect to `slack.com` and its subdomains on port 443. It uses
the `https_proxy` setting of LibreNMS if you have one.

#### 4. Link Slack users to LibreNMS users

LibreNMS uses the email address to find out who clicked a button. The LibreNMS
user must:

- have the same email address as the Slack account
- be enabled
- be the only LibreNMS user with that email address
- have permission to update the alert

LibreNMS refuses everyone else, and tells only them why. It also refuses people
from other organizations in shared channels.

#### 5. Test it

1. Click the test button of the transport in LibreNMS. A test message with a
   **Test buttons** button appears in the channel.
2. Click **Test buttons**. Slack shows you which LibreNMS user you are linked to.

#### Troubleshooting

To see what the listener does, stop the service and run it by hand as the
`librenms` user:

```bash
lnms slack:listen -v
```

| Problem | Solution |
| --- | --- |
| The transport test fails with `not_in_channel` or `channel_not_found` | Check the channel name. For a private channel, invite the app |
| The transport test fails with `invalid_auth` or `not_allowed_token_type` | Check that the bot token and the app token are not swapped and that the app is still installed |
| The transport test fails with `missing_scope` | Add the missing scope and install the app again |
| Slack shows a warning next to the button after a click | The listener is not running or not connected. Check `systemctl status librenms-slack` |
| *LibreNMS cannot see an email address for your Slack account* | Add the scope `users:read.email` and install the app again |
| *No LibreNMS user has the email address ...* | Set this email address for the LibreNMS user |
