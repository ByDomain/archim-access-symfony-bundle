Feature: The caller's account
  Whoever signed in at a trusted issuer calls GET /access/v1/me with its access token, and Access answers with the
  caller's account, registered at the first call: a person, awaiting activation by an administrator.

  Scenario: A subject Access does not know is registered at its first sign-in
    When "ewa" sends a "GET" request to "/access/v1/me"
    Then the response status is 200
    And the response body is:
      """
      {
        "accountId": "{account of ewa}",
        "kind": "person",
        "issuer": "https://issuer.archim.test/realms/archim",
        "subject": "ewa",
        "status": "awaiting_activation",
        "partyId": null,
        "registeredAt": "2026-12-01T10:00:00.000000+00:00",
        "grants": []
      }
      """
    And Access recorded 1 events for the account of "ewa"

  Scenario: A known subject signing in again is answered with its account, which does not change
    Given "ewa" sends a "GET" request to "/access/v1/me"
    When "ewa" sends a "GET" request to "/access/v1/me"
    Then the response status is 200
    And Access recorded 1 events for the account of "ewa"

  Scenario: Each subject has an account of its own
    Given "ewa" sends a "GET" request to "/access/v1/me"
    When "jan" sends a "GET" request to "/access/v1/me"
    Then the response status is 200
    And Access recorded 1 events for the account of "jan"
    And Access recorded 1 events for the account of "ewa"

  Scenario: The subject of an issuer Access does not trust is not registered
    When "ewa" of the untrusted issuer sends a "GET" request to "/access/v1/me"
    Then the response is a 403 "about:blank" problem
    And Access holds no account

  Scenario: A request without an access token is not answered
    When I send a "GET" request to "/access/v1/me"
    Then the response is a 401 "about:blank" problem
    And the response header "WWW-Authenticate" is "Bearer"
    And Access holds no account

  Scenario Outline: An access token that cannot be validated is refused
    When "ewa" sends a "GET" request to "/access/v1/me" <token>
    Then the response is a 401 "about:blank" problem
    And the response header "WWW-Authenticate" is 'Bearer error="invalid_token"'
    And Access holds no account

    Examples:
      | token                                  |
      | with an expired token                  |
      | with a token for "archim-party"        |
      | with a token of another key            |

  Scenario: A token that is not a token at all is refused
    When I send a "GET" request to "/access/v1/me" with the token "not.a.token"
    Then the response is a 401 "about:blank" problem
    And the response header "WWW-Authenticate" is 'Bearer error="invalid_token"'
