Feature: An administrator changes an account
  The party an account acts for, its status and a reset of its credentials. Every change is safe to repeat.

  Background:
    Given the permissions are catalogued
    And "ada" has an active account holding the role "administrator"

  Scenario: A subject awaiting activation since its first sign-in is activated
    Given "ewa" sends a "GET" request to "/access/v1/me"
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/status" with:
      """
      {"status": "active"}
      """
    Then the response status is 204
    And the last event Access recorded for the account of "ewa" is "access.account_activated"
    When "ada" sends a "GET" request to "/access/v1/accounts/{account of ewa}"
    Then the response field "status" is '"active"'

  Scenario: An account is suspended, and suspending it again records nothing
    Given "ewa" has an active account
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/status" with:
      """
      {"status": "suspended"}
      """
    And "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/status" with:
      """
      {"status": "suspended"}
      """
    Then the response status is 204
    And Access recorded 2 events for the account of "ewa"
    And the last event Access recorded for the account of "ewa" is "access.account_suspended"

  Scenario Outline: A status an account is not set to
    Given "ewa" has an active account
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/status" with:
      """
      <body>
      """
    Then the response is a 400 "malformed-request" problem

    Examples:
      | body                              |
      | {"status": "awaiting_activation"} |
      | {"status": "deleted"}             |
      | {}                                |

  Scenario: An account acts for a party Access knows
    Given "ewa" has an active account
    And Access knows the party "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/party" with:
      """
      {"partyId": "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"}
      """
    Then the response status is 204
    When "ada" sends a "GET" request to "/access/v1/accounts/{account of ewa}"
    Then the response field "partyId" is '"4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"'

  Scenario: A party Access does not know is refused
    Given "ewa" has an active account
    When "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/party" with:
      """
      {"partyId": "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"}
      """
    Then the response is a 422 "refused" problem

  Scenario: A person's provider is asked to reset their credentials, after the request is answered
    Given "ewa" has an active account
    When "ada" sends a "POST" request to "/access/v1/accounts/{account of ewa}/credentials-reset"
    Then the response status is 202
    And the last event Access recorded for the account of "ewa" is "access.credentials_reset_requested"

  Scenario: The person of an issuer without a provider directory resets their credentials at the provider
    Given "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://plain.archim.test/realms/plain", "subject": "ewa", "kind": "person"}
      """
    When "ada" sends a "POST" request to "/access/v1/accounts/{account at the issuer without a directory of ewa}/credentials-reset"
    Then the response is a 422 "refused" problem

  Scenario: A machine client's credentials are managed at the provider
    Given "connector" has a machine client account
    When "ada" sends a "POST" request to "/access/v1/accounts/{account of connector}/credentials-reset"
    Then the response is a 422 "refused" problem

  Scenario Outline: A change of an account Access does not hold
    When "ada" sends a "<method>" request to "/access/v1/accounts/6d1f0e2a-7c4b-5e9d-8a3f-2b1c0d9e8f7a/<change>" with:
      """
      {"status": "active", "partyId": "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"}
      """
    Then the response is a 404 "not-found" problem

    Examples:
      | method | change            |
      | PUT    | status            |
      | PUT    | party             |
      | POST   | credentials-reset |
