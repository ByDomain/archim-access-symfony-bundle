Feature: An administrator invites a person
  The issuer's provider directory creates or finds the user with the address and sends the invitation; Access
  registers the subject it answers, active. The address goes to the provider only.

  Background:
    Given the permissions are catalogued
    And "ada" has an active account holding the role "administrator"

  Scenario: A person is invited, and their account is active
    Given Access knows the party "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"
    When "ada" sends a "POST" request to "/access/v1/invitations" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "email": "ewa@example.com", "partyId": "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"}
      """
    Then the response status is 200
    And the response field "kind" is '"person"'
    And the response field "status" is '"active"'
    And the response field "partyId" is '"4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"'
    And the invitations sent are to "ewa@example.com"

  Scenario: Inviting a person again answers the same account
    Given "ada" sends a "POST" request to "/access/v1/invitations" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "email": "ewa@example.com"}
      """
    When "ada" sends a "POST" request to "/access/v1/invitations" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "email": "ewa@example.com"}
      """
    Then the response status is 200
    And the accounts Access holds are 2

  Scenario Outline: An invitation Access does not send
    When "ada" sends a "POST" request to "/access/v1/invitations" with:
      """
      <body>
      """
    Then the response is a <status> "<type>" problem
    And the invitations sent are to "nobody"

    Examples:
      | body                                                                                  | status | type              |
      | {"issuer": "https://untrusted.archim.test/realms/other", "email": "ewa@example.com"}  | 422    | refused           |
      | {"issuer": "https://issuer.archim.test/realms/archim", "email": "not an address"}     | 422    | invalid-value     |
      | {"issuer": "https://issuer.archim.test/realms/archim"}                                | 400    | malformed-request |

  Scenario: A trusted issuer without a provider directory registers its subjects instead
    When "ada" sends a "POST" request to "/access/v1/invitations" with:
      """
      {"issuer": "https://plain.archim.test/realms/plain", "email": "ewa@example.com"}
      """
    Then the response is a 422 "refused" problem
