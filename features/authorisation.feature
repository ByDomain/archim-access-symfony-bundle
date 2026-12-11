Feature: Who may administer accounts
  Access decides from its own accounts: the caller's issuer is trusted, its account active and holding one of the
  permissions the request needs everywhere. Reading accounts needs access.manage_accounts or access.grant; changing
  them, access.manage_accounts; granting and revoking roles, access.grant. Anything less is refused without saying why,
  before the path is looked at.

  Background:
    Given the permissions are catalogued

  Scenario Outline: A caller without the permission is refused
    Given <caller>
    When "ewa" sends a "GET" request to "/access/v1/accounts"
    Then the response is a 403 "about:blank" problem

    Examples:
      | caller                                                          |
      | "ewa" sends a "GET" request to "/access/v1/me"                   |
      | "ewa" has an active account                                     |
      | "ewa" has an active account holding the role "viewer"           |
      | "ewa" has a suspended account holding the role "administrator"  |

  Scenario: A subject Access does not know is refused, and not registered
    When "ewa" sends a "GET" request to "/access/v1/accounts"
    Then the response is a 403 "about:blank" problem
    And Access holds no account

  Scenario: The subject of an issuer Access does not trust is refused
    When "ewa" of the untrusted issuer sends a "GET" request to "/access/v1/accounts"
    Then the response is a 403 "about:blank" problem

  Scenario: A request without an access token is not answered
    When I send a "GET" request to "/access/v1/accounts"
    Then the response is a 401 "about:blank" problem
    And the response header "WWW-Authenticate" is "Bearer"

  Scenario: A caller refused learns nothing of the account a path names
    Given "ewa" has an active account
    When "ewa" sends a "GET" request to "/access/v1/accounts/not-an-account"
    Then the response is a 403 "about:blank" problem

  Scenario: A role on one resource does not give Access's permissions
    Given "ewa" has an active account
    And "ada" has an active account holding the role "administrator"
    And "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/administrator/party/4b9c3c1e"
    When "ewa" sends a "GET" request to "/access/v1/accounts"
    Then the response is a 403 "about:blank" problem

  Scenario: A role holding only access.grant reads accounts and grants roles, and does not manage accounts
    Given the role "granter" holds "access.grant"
    And "gil" has an active account holding the role "granter"
    And "ewa" has an active account
    When "gil" sends a "GET" request to "/access/v1/accounts/{account of ewa}"
    Then the response status is 200
    When "gil" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/granter"
    Then the response status is 204
    When "gil" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/status" with:
      """
      {"status": "suspended"}
      """
    Then the response is a 403 "about:blank" problem
    When "gil" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "jan", "kind": "person"}
      """
    Then the response is a 403 "about:blank" problem
    When "gil" sends a "POST" request to "/access/v1/invitations" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "email": "jan@example.com"}
      """
    Then the response is a 403 "about:blank" problem
    And the invitations sent are to "nobody"

  Scenario Outline: An account grants only what it holds itself, so access.grant alone escalates nothing
    Given the role "granter" holds "access.grant"
    And "gil" has an active account holding the role "granter"
    And "ewa" has an active account
    When "gil" sends a "PUT" request to "/access/v1/accounts/{account of <to>}/grants/<role>"
    Then the response is a 422 "refused" problem
    And the account of "<to>" does not hold the role "<role>"

    Examples:
      | to  | role          |
      | gil | administrator |
      | ewa | administrator |
      | ewa | viewer        |

  Scenario: An account holding a role on one resource grants it on that resource only
    Given "ada" has an active account holding the role "administrator"
    And the role "granter" holds "access.grant"
    And "gil" has an active account holding the role "granter"
    And "ewa" has an active account
    And "ada" sends a "PUT" request to "/access/v1/accounts/{account of gil}/grants/editor/channel/summer"
    When "gil" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/editor/channel/summer"
    Then the response status is 204
    When "gil" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/editor/channel/winter"
    Then the response is a 422 "refused" problem
    When "gil" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/editor"
    Then the response is a 422 "refused" problem

  Scenario: A role holding only access.manage_accounts manages accounts, and does not grant roles
    Given the role "keeper" holds "access.manage_accounts"
    And "kim" has an active account holding the role "keeper"
    And "ewa" has an active account
    When "kim" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/status" with:
      """
      {"status": "suspended"}
      """
    Then the response status is 204
    When "kim" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/viewer"
    Then the response is a 403 "about:blank" problem
