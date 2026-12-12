Feature: Roles, defined by an administrator from the modules' catalogues
  A role is a named set of the permissions the modules' catalogues hold. An administrator defines a role, sets all its
  permissions at once and removes it. The caller puts into a role only permissions it holds itself, everywhere; the
  shipped administrator keeps Access's own permissions.

  Background:
    Given the permissions are catalogued
    And "ada" has an active account holding the role "administrator"

  Scenario: The roles are listed by name, the shipped ones with the catalogues' defaults
    When "ada" sends a "GET" request to "/access/v1/roles"
    Then the response status is 200
    And the response body is:
      """
      {
        "roles": [
          {"role": "administrator", "permissions": ["access.grant", "access.manage_accounts", "catalog.edit", "catalog.view"], "shipped": true},
          {"role": "editor", "permissions": ["catalog.edit", "catalog.view"], "shipped": true},
          {"role": "viewer", "permissions": ["catalog.view"], "shipped": true}
        ]
      }
      """

  Scenario: A role is defined, and defining it again with the same permissions changes nothing
    When "ada" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["catalog.view", "access.grant", "catalog.view"]}
      """
    Then the response status is 201
    And the response header "Location" is "/access/v1/roles/auditor"
    And the response body is:
      """
      {"role": "auditor", "permissions": ["access.grant", "catalog.view"], "shipped": false}
      """
    When "ada" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["access.grant", "catalog.view"]}
      """
    Then the response status is 200
    When "ada" sends a "GET" request to "/access/v1/roles/auditor"
    Then the response body is:
      """
      {"role": "auditor", "permissions": ["access.grant", "catalog.view"], "shipped": false}
      """

  Scenario: All the permissions of a role are set at once
    Given "ada" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["catalog.view"]}
      """
    When "ada" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["catalog.edit"]}
      """
    Then the response status is 200
    And the response field "permissions" is '["catalog.edit"]'

  Scenario: A role with no permission is a role
    When "ada" sends a "PUT" request to "/access/v1/roles/guest" with:
      """
      {"permissions": []}
      """
    Then the response status is 201
    And the response field "permissions" is '[]'

  Scenario Outline: A role Access does not define
    When "ada" sends a "PUT" request to "/access/v1/roles/<role>" with:
      """
      <body>
      """
    Then the response is a <status> "<type>" problem

    Examples:
      | role    | body                                | status | type              |
      | auditor | {"permissions": ["catalog.erase"]}  | 422    | refused           |
      | auditor | {"permissions": ["not a name"]}     | 422    | invalid-value     |
      | Auditor | {"permissions": ["catalog.view"]}   | 422    | invalid-value     |
      | auditor | {}                                  | 400    | malformed-request |
      | auditor | {"permissions": null}               | 400    | malformed-request |
      | auditor | {"permissions": "catalog.view"}     | 400    | malformed-request |

  Scenario Outline: A role that is not defined is not found
    When "ada" sends a "GET" request to "/access/v1/roles/<role>"
    Then the response is a 404 "not-found" problem

    Examples:
      | role    |
      | auditor |
      | Auditor |

  Scenario: The administrator keeps Access's own permissions
    When "ada" sends a "PUT" request to "/access/v1/roles/administrator" with:
      """
      {"permissions": ["access.grant", "catalog.edit", "catalog.view"]}
      """
    Then the response is a 422 "refused" problem
    When "ada" sends a "PUT" request to "/access/v1/roles/administrator" with:
      """
      {"permissions": ["access.grant", "access.manage_accounts"]}
      """
    Then the response status is 200

  Scenario: An account puts into a role only permissions it holds everywhere, and takes away any
    Given the role "keeper" holds "access.manage_accounts"
    And "kim" has an active account holding the role "keeper"
    When "kim" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["catalog.view"]}
      """
    Then the response is a 422 "refused" problem
    When "kim" sends a "PUT" request to "/access/v1/roles/viewer" with:
      """
      {"permissions": ["catalog.view", "catalog.edit"]}
      """
    Then the response is a 422 "refused" problem
    When "kim" sends a "PUT" request to "/access/v1/roles/editor" with:
      """
      {"permissions": ["catalog.view"]}
      """
    Then the response status is 200
    When "kim" sends a "PUT" request to "/access/v1/roles/clerk" with:
      """
      {"permissions": ["access.manage_accounts"]}
      """
    Then the response status is 201

  Scenario: A role on one resource puts nothing into a role
    Given the role "keeper" holds "access.manage_accounts"
    And "kim" has an active account holding the role "keeper"
    And "ada" sends a "PUT" request to "/access/v1/accounts/{account of kim}/grants/editor/channel/summer"
    When "kim" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["catalog.view"]}
      """
    Then the response is a 422 "refused" problem

  Scenario: A role is removed, and removing it again changes nothing
    Given "ada" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["catalog.view"]}
      """
    When "ada" sends a "DELETE" request to "/access/v1/roles/auditor"
    Then the response status is 204
    When "ada" sends a "DELETE" request to "/access/v1/roles/auditor"
    Then the response status is 204
    When "ada" sends a "GET" request to "/access/v1/roles/auditor"
    Then the response is a 404 "not-found" problem

  Scenario Outline: A role that stays
    Given "ewa" has an active account
    And "ada" sends a "PUT" request to "/access/v1/roles/auditor" with:
      """
      {"permissions": ["catalog.view"]}
      """
    And "ada" sends a "PUT" request to "/access/v1/accounts/{account of ewa}/grants/auditor"
    When "ada" sends a "DELETE" request to "/access/v1/roles/<role>"
    Then the response is a 422 "refused" problem

    Examples:
      | role    |
      | viewer  |
      | auditor |

  Scenario: The catalogues are listed by module, as the modules' apps sent them
    When "ada" sends a "GET" request to "/access/v1/catalogues"
    Then the response status is 200
    And the catalogues answered are of "access, catalog"
    And the response field "catalogues" holds, for "catalog":
      """
      {
        "module": "catalog",
        "publishedAt": "2026-12-01T10:00:00.000000+00:00",
        "permissions": [
          {"permission": "catalog.edit", "description": "Edit the catalogue", "defaultRoles": ["administrator", "editor"], "resourceKinds": ["channel"]},
          {"permission": "catalog.view", "description": "View the catalogue", "defaultRoles": ["administrator", "editor", "viewer"], "resourceKinds": []}
        ]
      }
      """

  Scenario: Whoever grants roles reads the roles and the catalogues, and does not change them
    Given the role "granter" holds "access.grant"
    And "gil" has an active account holding the role "granter"
    When "gil" sends a "GET" request to "/access/v1/roles"
    Then the response status is 200
    When "gil" sends a "GET" request to "/access/v1/catalogues"
    Then the response status is 200
    When "gil" sends a "PUT" request to "/access/v1/roles/clerk" with:
      """
      {"permissions": ["access.grant"]}
      """
    Then the response is a 403 "about:blank" problem
    When "gil" sends a "DELETE" request to "/access/v1/roles/granter"
    Then the response is a 403 "about:blank" problem

  Scenario: Whoever holds neither reads no role
    Given "ewa" has an active account holding the role "viewer"
    When "ewa" sends a "GET" request to "/access/v1/roles"
    Then the response is a 403 "about:blank" problem
    When "ewa" sends a "GET" request to "/access/v1/catalogues"
    Then the response is a 403 "about:blank" problem
