Feature: Every deploy of Access, and its installation from the deployment's configuration
  Once its migrations ran, a deploy replaces Access's own catalogue, which defines the shipped administrator. Until
  Access is installed, it also registers the accounts the deployment needs from the start, active, with their roles
  everywhere: the first administrator, and the machine clients. A deploy refused in part says what Access refused and
  fails; running it again completes the installation. Once installed, the configuration is not applied again: the
  accounts are the administrators'. Only an installation from scratch, on an empty database, applies it anew.

  The deployment of these scenarios names the administrator "root", the machine client "erp" holding "viewer", and the
  machine client "shop" holding "viewer" and acting for the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41".

  Scenario: Access is deployed, and the first administrator administers it
    Given the permissions are catalogued
    And Access knows the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    When Access is deployed
    Then the deploy succeeds
    And the account of "root" is an active "person" holding "administrator"
    And the account of "erp" is an active "client" holding "viewer"
    And the account of "shop" is an active "client" holding "viewer"
    And the account of "shop" acts for the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    When "root" sends a "GET" request to "/access/v1/accounts/{account of erp}"
    Then the response status is 200
    And the response field "grants" is '[{"role": "viewer", "resource": null, "grantedAt": "2026-12-01T10:00:00.000000+00:00"}]'

  Scenario: Deploying again changes nothing
    Given the permissions are catalogued
    And Access knows the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    And Access is deployed
    When Access is deployed
    Then the deploy succeeds, Access being installed already
    And the accounts Access holds are 3
    And the last event Access recorded for the account of "root" is "access.role_granted"

  Scenario: Once installed, a role an administrator revoked stays revoked
    Given the permissions are catalogued
    And Access knows the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    And Access is deployed
    And "root" sends a "DELETE" request to "/access/v1/accounts/{account of erp}/grants/viewer"
    When Access is deployed
    Then the deploy succeeds, Access being installed already
    And the account of "erp" is an active "client" holding "no role"

  Scenario: Once installed, the configuration is not applied, even to an account it names that is not registered
    Given the catalogues were published at "2026-11-30T10:00:00+00:00"
    And Access knows the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    And Access was installed before
    When Access is deployed
    Then the deploy succeeds, Access being installed already
    And Access holds no account
    And Access's catalogue was published at "2026-12-01T10:00:00+00:00"

  Scenario: A first deploy, before any module's catalogue defines the roles of its machine clients, is completed by the next
    Given Access knows the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    When Access is deployed
    Then the deploy fails, refusing:
      """
      client erp of https://issuer.archim.test/realms/archim: Role viewer is not defined
      client shop of https://issuer.archim.test/realms/archim: Role viewer is not defined
      """
    And the account of "root" is an active "person" holding "administrator"
    And the account of "erp" is an active "client" holding "no role"
    Given the permissions are catalogued
    When Access is deployed
    Then the deploy succeeds
    And the account of "erp" is an active "client" holding "viewer"

  Scenario: A machine client acting for a party Access does not know yet is registered by the next deploy
    Given the permissions are catalogued
    When Access is deployed
    Then the deploy fails, refusing:
      """
      client shop of https://issuer.archim.test/realms/archim: Party 7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41 is not known (yet) from Party's public events
      """
    And the accounts Access holds are 2
    Given Access knows the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    When Access is deployed
    Then the deploy succeeds
    And the account of "shop" acts for the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    And the account of "shop" is an active "client" holding "viewer"

  Scenario: Once installed, an account an administrator suspended stays suspended
    Given the permissions are catalogued
    And Access knows the party "7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41"
    And Access is deployed
    And "ada" has an active account holding the role "administrator"
    And "ada" sends a "PUT" request to "/access/v1/accounts/{account of erp}/status" with:
      """
      {"status": "suspended"}
      """
    When Access is deployed
    Then the deploy succeeds, Access being installed already
    And the last event Access recorded for the account of "erp" is "access.account_suspended"
