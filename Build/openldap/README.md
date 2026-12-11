# OpenLDAP for the integration tests

Most of the functional tests run against an in-memory directory
(`Tests/Support/FakeLdapUtility.php`). Tests with the PHP group `openldap`
(`Tests/Functional/OpenLdap`) run against a real OpenLDAP server instead, in order
to check what the fake cannot reproduce (size limits, paged results, extensible
matches, aliases, ...). They are skipped unless the environment variable
`LDAP_HOST` is set.

## In CI

The job `openldap` runs `install.sh` (installs `slapd` with `apt` and loads the
LDIF files of this directory) and then the tests.

## Locally

With Docker (any Ubuntu image works, the script is the one used by CI):

```bash
docker run -d --name slapd -p 3389:389 -v "$PWD/Build/openldap:/b:ro" ubuntu:24.04 \
    bash -c 'cp -r /b /tmp/b && /tmp/b/install.sh && tail -f /dev/null'
# wait for "OpenLDAP is ready" in `docker logs slapd`

LDAP_HOST=127.0.0.1 LDAP_PORT=3389 composer test:openldap
```

When running the tests inside DDEV, use `LDAP_HOST=host.docker.internal`.

## Directory

Base DN `dc=example,dc=com`.

| Account                              | Password     | Notes                                          |
|--------------------------------------|--------------|------------------------------------------------|
| `cn=admin,dc=example,dc=com`         | `admin`      | Administrator, no limits                       |
| `cn=reader,dc=example,dc=com`        | `reader`     | Regular account, limited to 500 entries        |
| `cn=bulkreader,dc=example,dc=com`    | `bulkreader` | Regular account, no limit with paged results   |

`ou=people` contains `newton` (`gravity`), `einstein` (`relativity`) and `tesla`
(`alternating`), `ou=groups` contains `scientists` and `staff`, and `ou=bulk`
contains 600 users (`bulk001` to `bulk600`) and `ou=bulkgroups` 600 groups (`bulkgroup001` to
`bulkgroup600`), the user `cn=Jane Roe,ou=people` being member of each of them.

`ou=IT-Services,dc=example,dc=com` reproduces the directory of issue #231 (users
`cn=John Doe`, `cn=Jimmy Newtron`, `cn=Jane Roe` and `cn=Max Outsider` (not member of any group) in `ou=people`, member of the groups
`group1` and `group2` by means of aliases in `ou=WWW,ou=IT-Services`).

`ou=posix,dc=example,dc=com` reproduces the RFC 2307 (NIS) schema of issue #6: the user
`curie` (`radium`) has `gidNumber` 1000, the `posixGroup` `physicists` having this
`gidNumber` does not list the user (the group `chemists` does by means of `memberUid`).
