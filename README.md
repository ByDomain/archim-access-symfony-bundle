# archim/access-symfony-bundle

The Access module of [ArchIM](https://github.com/ByDomain/ArchIM) (`archim/access`) in a Symfony kernel, alone or next
to other modules and the application's own code.

## What it provides

- Access's services, wired from its assembly (`ArchIM\Access\Infrastructure\AccessAssembly`).
- Access's ports with their defaults (references read from the kernel's database; no provider directory), each
  replaceable by the application's own service.
- The issuers it trusts, from its configuration: by default none, so nobody is registered until the application names
  its issuers.
- Its channels (`access.party_events`, `access.provider_directory`), its history to re-publish to a consumer deployed
  later, and its Doctrine migrations.
- Its HTTP API, `/access/v1`: `GET /access/v1/me`, the caller's account, registered at its first sign-in; and the
  administration of accounts: reading and registering them, invitations through the issuer's provider directory, the
  party an account acts for, its status, a reset of its credentials and its grants; roles, defined, changed and
  removed; the modules' catalogues, read. The definition is
  `api/openapi.yaml` in `archim/access-contract`.
- The step of every deploy, `bin/console archim:access:deploy`, after the migrations: Access's own catalogue replaced,
  then, at the installation only, the first administrator and the machine clients of its configuration registered,
  active, with their roles everywhere. When Access refuses some of it (a role or a party not known yet), it deploys
  the rest, names each refusal and fails, and running it again completes the installation. Once installed (Access's row of the
  runtime's `Installations`), the configuration of accounts is not applied again. Without a first administrator
  configured, Access is not installed.

## Configuration

```yaml
archim_access:
    trusted_issuers:          # values may come from the environment: the container may be compiled elsewhere
        - { issuer: '%env(ACCESS_ISSUER)%', activate_on_sign_in: false }
    ports:
        ArchIM\Access\ProviderDirectory\ProviderDirectories: App\Access\Directories
    deployment:               # what archim:access:deploy registers when it installs Access
        administrators:       # holding the shipped administrator everywhere
            - { issuer: '%env(ACCESS_ISSUER)%', subject: '%env(ACCESS_ADMINISTRATOR)%' }
        # a list of { issuer, subject, roles, party }, or the environment variable holding it as JSON
        machine_clients: '%env(json:ACCESS_MACHINE_CLIENTS)%'
```

```yaml
# config/routes.yaml
archim_access:
    resource: '@ArchIMAccessBundle/config/routes.php'
```

The access token of every request to Access's API is validated by the application's firewall, with Symfony Security's
`access_token` authenticator and its `oidc` handler; `InvalidAccessToken` answers a token it refuses as
`application/problem+json`. A request without a token never registers anybody. The firewall's user is the token's
claims, not an account: `GET /access/v1/me` registers subjects Access does not know yet. What a caller may do Access
decides itself, from its own read model: the administration needs an active account of a trusted issuer holding
`access.manage_accounts` (accounts) or `access.grant` (grants) everywhere; anything less is `403`.

```yaml
# config/packages/security.yaml
security:
    firewalls:
        access_api:
            pattern: ^/access/v1/
            stateless: true
            access_token:
                token_handler:
                    oidc:
                        audience: archim-access
                        issuers: ['%env(ACCESS_ISSUER)%']
                        algorithms: [RS256]
                        discovery:
                            base_uri: ['%env(ACCESS_ISSUER)%/']
                failure_handler: ArchIM\AccessSymfonyBundle\Security\InvalidAccessToken
```

One audience as a string and the issuers named, as above, is the form security-bundle 7.4 takes as well as 8.x. The
firewall needs `symfony/security-bundle`, `symfony/http-client` (discovery) and `web-token/jwt-library`. Requires
`archim/runtime-symfony-bundle`, enabled before it. Its migrations run with `doctrine/doctrine-migrations-bundle`.

## Tests

The HTTP API's Behat scenarios (`features/`) run through a test kernel on a database of their own, emptied before every
scenario (`BEHAT_DATABASE_DSN`, by default `archim_access_behat` next to `DATABASE_DSN`), with tokens signed by the test
issuer of `archim/testing`:

```
bin/behat -c packages/access-symfony-bundle/behat.dist.php --strict
```

## Documentation

- [Using a module][using-a-module]: installing a module's bundle.
- [Deploying a module][deploying-a-module]: what to run on every deployment, and once when it joins a running system.
- [Identity and access][access]: the module's model.
- [Changing the HTTP API][http-api-changes].

## License

Apache License 2.0: see the `LICENSE` file.

[using-a-module]: https://github.com/ByDomain/ArchIM/blob/master/docs/guides/using-a-module.md
[deploying-a-module]: https://github.com/ByDomain/ArchIM/blob/master/docs/guides/deploying-a-module.md
[access]: https://github.com/ByDomain/ArchIM/blob/master/docs/knowledge-base/target-model/contexts/identity-and-access.md
[http-api-changes]: https://github.com/ByDomain/ArchIM/blob/master/docs/knowledge-base/engineering/http-api-changes.md
