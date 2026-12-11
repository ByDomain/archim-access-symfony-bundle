Feature: Accounts, read and registered by an administrator
  An administrator reads the accounts and registers the subjects of a trusted issuer, persons or machine clients,
  active at once. Access decides who may: an active account holding Access's permissions everywhere, which the shipped
  administrator role holds once Access's catalogue is in place.

  Background:
    Given the permissions are catalogued
    And "ada" has an active account holding the role "administrator"

  Scenario: An administrator registers a person, who is active at once
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person"}
      """
    Then the response status is 201
    And the response header "Location" is "/access/v1/accounts/{account of ewa}"
    And the response body is:
      """
      {
        "accountId": "{account of ewa}",
        "kind": "person",
        "issuer": "https://issuer.archim.test/realms/archim",
        "subject": "ewa",
        "status": "active",
        "partyId": null,
        "registeredAt": "2026-12-01T10:00:00.000000+00:00",
        "grants": []
      }
      """

  Scenario: A machine client is registered acting for a party Access knows
    Given Access knows the party "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "connector", "kind": "client", "partyId": "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"}
      """
    Then the response status is 201
    And the response field "kind" is '"client"'
    And the response field "partyId" is '"4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"'

  Scenario: Registering a subject awaiting activation since its first sign-in activates it
    Given "ewa" sends a "GET" request to "/access/v1/me"
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person"}
      """
    Then the response status is 200
    And the response field "status" is '"active"'

  Scenario: Registering an account again with the same data changes nothing
    Given "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person"}
      """
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person"}
      """
    Then the response status is 200
    And Access recorded 1 events for the account of "ewa"

  Scenario: An account registered with other data is a conflict
    Given "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person"}
      """
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "client"}
      """
    Then the response is a 409 "conflict" problem
    And Access recorded 1 events for the account of "ewa"

  Scenario: An account registered acting for another party is a conflict
    Given Access knows the party "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"
    And Access knows the party "9a0e5d2b-1c3f-4e6a-8b7d-2f4c6e8a0b1d"
    And "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person", "partyId": "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"}
      """
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person", "partyId": "9a0e5d2b-1c3f-4e6a-8b7d-2f4c6e8a0b1d"}
      """
    Then the response is a 409 "conflict" problem
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person"}
      """
    Then the response status is 200

  Scenario Outline: A registration Access does not carry out
    When "ada" sends a "POST" request to "/access/v1/accounts" with:
      """
      <body>
      """
    Then the response is a <status> "<type>" problem

    Examples:
      | body                                                                                                                                  | status | type              |
      | {"issuer": "https://untrusted.archim.test/realms/other", "subject": "ewa", "kind": "person"}                                          | 422    | refused           |
      | {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person", "partyId": "4b9c3c1e-3f5e-4a43-9c55-1b1f3c0d2a10"} | 422    | refused           |
      | {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "robot"}                                              | 400    | malformed-request |
      | {"issuer": "https://issuer.archim.test/realms/archim", "kind": "person"}                                                              | 400    | malformed-request |
      | {"issuer": "https://issuer.archim.test/realms/archim", "subject": "ewa", "kind": "person", "partyId": "not-a-uuid"}                    | 400    | malformed-request |
      | {"issuer": "not an url", "subject": "ewa", "kind": "person"}                                                                          | 422    | invalid-value     |

  Scenario: An account is read by its id
    When "ada" sends a "GET" request to "/access/v1/accounts/{account of ada}"
    Then the response status is 200
    And the response field "grants" is '[{"role": "administrator", "resource": null, "grantedAt": "2026-12-01T10:00:00.000000+00:00"}]'

  Scenario Outline: A path naming no account names nothing
    When "ada" sends a "GET" request to "/access/v1/accounts/<accountId>"
    Then the response is a 404 "not-found" problem

    Examples:
      | accountId                            |
      | 6d1f0e2a-7c4b-5e9d-8a3f-2b1c0d9e8f7a |
      | not-an-account                       |

  Scenario: The accounts are listed by issuer and subject, filtered by status and paged
    Given "ewa" sends a "GET" request to "/access/v1/me"
    And "jan" has an active account
    When "ada" sends a "GET" request to "/access/v1/accounts"
    Then the response status is 200
    And the accounts answered are those of "ada, ewa, jan"
    When "ada" sends a "GET" request to "/access/v1/accounts?status=active"
    Then the accounts answered are those of "ada, jan"
    When "ada" sends a "GET" request to "/access/v1/accounts?limit=1&offset=1"
    Then the accounts answered are those of "ewa"

  Scenario Outline: A query that cannot be read
    When "ada" sends a "GET" request to "/access/v1/accounts?<query>"
    Then the response is a 400 "malformed-request" problem

    Examples:
      | query               |
      | status=deleted      |
      | limit=0             |
      | limit=501           |
      | offset=-1           |
      | partyId=not-a-uuid  |
      | status[]=active     |
