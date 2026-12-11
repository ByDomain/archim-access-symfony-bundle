Feature: An administrator grants and revokes roles
  A role is granted everywhere or on one resource of a module. The account holds the grant afterwards, or does not;
  each request is safe to repeat.

  Background:
    Given the permissions are catalogued
    And "ada" has an active account holding the role "administrator"
    And "ewa" has an active account

  Scenario: A role is granted everywhere and on one resource
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/viewer"
    Then the response status is 204
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/editor/channel/summer%2F2027"
    Then the response status is 204
    When "ada" sends a "GET" request to "/access/v1/accounts/{account of ewa}"
    Then the response field "grants" is:
      """
      [
        {"role": "editor", "resource": {"kind": "channel", "id": "summer/2027"}, "grantedAt": "2026-12-01T10:00:00.000000+00:00"},
        {"role": "viewer", "resource": null, "grantedAt": "2026-12-01T10:00:00.000000+00:00"}
      ]
      """

  Scenario: Granting a role the account holds records nothing
    Given "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/viewer"
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/viewer"
    Then the response status is 204
    And Access recorded 2 events for the account of "ewa"

  Scenario: A role is revoked, everywhere and on one resource, and revoking it again records nothing
    Given "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/viewer"
    And "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/editor/channel/summer"
    When "ada" sends a "DELETE" request to "/access/v1/accounts/{account of ewa}/grants/editor/channel/summer"
    And "ada" sends a "DELETE" request to "/access/v1/accounts/{account of ewa}/grants/editor/channel/summer"
    Then the response status is 204
    And Access recorded 4 events for the account of "ewa"
    When "ada" sends a "DELETE" request to "/access/v1/accounts/{account of ewa}/grants/viewer"
    Then the response status is 204
    When "ada" sends a "GET" request to "/access/v1/accounts/{account of ewa}"
    Then the response field "grants" is '[]'

  Scenario: A role that is not defined cannot be granted
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/auditor"
    Then the response is a 422 "refused" problem

  Scenario Outline: A grant Access does not accept
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/<grant>"
    Then the response is a 422 "invalid-value" problem

    Examples:
      | grant              |
      | Viewer             |
      | viewer/Channel/one |

  Scenario: A grant of an account Access does not hold
    When "ada" sends a "PUT" request to "/access/v1/accounts/6d1f0e2a-7c4b-5e9d-8a3f-2b1c0d9e8f7a/grants/viewer"
    Then the response is a 404 "not-found" problem
