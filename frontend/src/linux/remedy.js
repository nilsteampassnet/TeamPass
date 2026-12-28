// Commands to run on a server that refuses TeamPass. They are only shown and copied: TeamPass runs none of them.
// What comes from the form or from the server is checked before it is written in a command.

const PACKAGES = {
  debian: ['sudo apt-get update', 'sudo apt-get install -y passwd sudo'],
  rhel: ['sudo dnf install -y shadow-utils sudo'],
  suse: ['sudo zypper install -y shadow sudo'],
  arch: ['sudo pacman -S --needed shadow sudo'],
  alpine: ['sudo apk add shadow sudo']
}

const safeUser = user => /^[a-z_][a-z0-9_.-]{0,63}\$?$/i.test(String(user).trim()) ? String(user).trim() : '<ssh-user>'

/**
 * @param {{host: string, port: number, user: string}} server Server
 * @param {string} code What failed, such as ERR_AUTH_FAILED
 * @param {object} texts Texts of the page
 * @returns {string} What to look at when TeamPass cannot connect
 */
export function reachCommands ({ host, port, user }, code, texts) {
  const name = /^[a-z0-9_.:][a-z0-9_.:-]*$/i.test(String(host).trim()) ? String(host).trim() : '<hostname>'
  return [
    '# ' + texts.lapr_remediation_from_teampass,
    'getent hosts ' + name,
    `nc -vz ${name} ${Number(port) || 22}`,
    '',
    '# ' + texts.lapr_remediation_from_endpoint,
    'sudo systemctl status ssh || sudo systemctl status sshd',
    'sudo ss -lntp',
    'id ' + safeUser(user),
    ...(code === 'ERR_AUTH_FAILED'
      ? ['sudo sshd -T | grep -E "^(passwordauthentication|pubkeyauthentication|permitrootlogin)"', 'sudo journalctl -u ssh -u sshd -n 50 --no-pager']
      : [])
  ].join('\n')
}

/**
 * @param {string} user Account TeamPass connects with
 * @param {{os_family: string=, is_root: boolean=}} system What the server says of itself
 * @param {object} texts Texts of the page
 * @returns {string} What gives this account the right to change passwords, and nothing else
 */
export function rightCommands (user, system, texts) {
  return [
    '# ' + texts.lapr_remediation_check_commands,
    'command -v chpasswd',
    'command -v sudo',
    '',
    '# ' + texts.lapr_remediation_prerequisites,
    ...(Object.hasOwn(PACKAGES, system.os_family) ? PACKAGES[system.os_family] : ['# ' + texts.lapr_remediation_install_packages]),
    '',
    ...(system.is_root === true
      ? ['# ' + texts.lapr_remediation_root_no_sudo, 'chpasswd </dev/null; echo $?']
      : [
          '# ' + texts.lapr_remediation_grant_privilege,
          'CHPASSWD_PATH="$(command -v chpasswd)"',
          'test -n "$CHPASSWD_PATH" || { echo "chpasswd not found" >&2; exit 1; }',
          `printf '%s\\n' '${safeUser(user)} ALL=(root) NOPASSWD: '"$CHPASSWD_PATH" | sudo tee /etc/sudoers.d/teampass-lapr >/dev/null`,
          'sudo chmod 0440 /etc/sudoers.d/teampass-lapr',
          'sudo visudo -cf /etc/sudoers.d/teampass-lapr',
          'sudo -n chpasswd </dev/null; echo $?'
        ])
  ].join('\n')
}
