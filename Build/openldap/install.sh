#!/usr/bin/env bash
#
# Installs and seeds a local OpenLDAP server (slapd) used by the integration tests
# (see Tests/Integration/OpenLdap). Meant for CI (Ubuntu), it can be run in a
# disposable container or VM as well.
#
#   Base DN:   dc=example,dc=com
#   Admin:     cn=admin,dc=example,dc=com / admin
#   Reader:    cn=reader,dc=example,dc=com / reader (no admin privilege, limited to 500 entries)
#   Bulk:      cn=bulkreader,dc=example,dc=com / bulkreader (no size limit with paged results)
#
set -euo pipefail

cd "$(dirname "$0")"

SUDO=''
if [ "$(id -u)" -ne 0 ]; then
    SUDO='sudo'
fi

export DEBIAN_FRONTEND=noninteractive
{
    echo 'slapd slapd/password1 password admin'
    echo 'slapd slapd/password2 password admin'
    echo 'slapd slapd/internal/adminpw password admin'
    echo 'slapd slapd/internal/generated_adminpw password admin'
    echo 'slapd slapd/domain string example.com'
    echo 'slapd shared/organization string Example'
    echo 'slapd slapd/backend select MDB'
    echo 'slapd slapd/purge_database boolean true'
    echo 'slapd slapd/move_old_database boolean true'
    echo 'slapd slapd/no_configuration boolean false'
} | $SUDO debconf-set-selections

# Some runners come without any Ubuntu archive in their apt sources ("Unable to locate package"):
# after a failure, add the official archive explicitly
for attempt in 1 2 3; do
    if $SUDO apt-get update -qq -o Acquire::Retries=5 && $SUDO apt-get install -y -qq slapd ldap-utils; then
        break
    fi
    if [ "$attempt" -eq 3 ]; then
        echo 'Could not install slapd' >&2
        exit 1
    fi
    echo "Installation of slapd failed (attempt $attempt), adding the Ubuntu archive and retrying..." >&2
    . /etc/os-release
    printf 'deb http://archive.ubuntu.com/ubuntu %s main universe\ndeb http://archive.ubuntu.com/ubuntu %s-updates main universe\ndeb http://security.ubuntu.com/ubuntu %s-security main universe\n' "$VERSION_CODENAME" "$VERSION_CODENAME" "$VERSION_CODENAME" | $SUDO tee /etc/apt/sources.list.d/fallback-ubuntu.list >/dev/null
    sleep $((attempt * 5))
done

$SUDO service slapd start || $SUDO service slapd restart

# Wait for the server to be ready
for _ in $(seq 1 30); do
    if ldapsearch -x -H ldap://localhost:389 -b '' -s base namingContexts >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

ADMIN_ARGS=(-x -H ldap://localhost:389 -D 'cn=admin,dc=example,dc=com' -w admin)

# Accounts which are not the administrator are limited by the server, by default to 500
# entries in total, even with paged results. "bulkreader" is allowed to get everything.
$SUDO ldapmodify -Y EXTERNAL -H ldapi:/// -f limits.ldif

ldapadd "${ADMIN_ARGS[@]}" -f structure.ldif
ldapadd "${ADMIN_ARGS[@]}" -f people.ldif
ldapadd "${ADMIN_ARGS[@]}" -f aliases.ldif
ldapadd "${ADMIN_ARGS[@]}" -f posix.ldif

# Lots of entries, to exercise the size limit of the server and paged results
{
    for i in $(seq -w 1 600); do
        printf 'dn: uid=bulk%s,ou=bulk,dc=example,dc=com\n' "$i"
        printf 'objectClass: inetOrgPerson\n'
        printf 'uid: bulk%s\n' "$i"
        printf 'cn: Bulk User %s\n' "$i"
        printf 'sn: User %s\n' "$i"
        printf 'mail: bulk%s@example.com\n\n' "$i"
    done
} | ldapadd "${ADMIN_ARGS[@]}"

# Lots of groups too, "Jane Roe" being member of each of them
{
    for i in $(seq -w 1 600); do
        printf 'dn: cn=bulkgroup%s,ou=bulkgroups,dc=example,dc=com\n' "$i"
        printf 'objectClass: groupOfNames\n'
        printf 'cn: bulkgroup%s\n' "$i"
        printf 'member: cn=Jane Roe,ou=people,dc=example,dc=com\n\n'
    done
} | ldapadd "${ADMIN_ARGS[@]}"

echo "OpenLDAP is ready: ldap://localhost:389 (base DN: dc=example,dc=com)"
