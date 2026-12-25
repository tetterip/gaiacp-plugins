# Changelog

Every version of this plugin, newest first. The version is in `plugin.json`; it is installed from the plugin catalogue.

## [1.1.2] - 2026-12-25

- A new service goes only under the Enhance customer GaiaCP made for the client. When Enhance already has a login with
  the client's email, the set up stops and says what to do, instead of using that login
- A site made elsewhere is still found by its owner's email and its domain; its customer becomes the client's once an
  admin adds it as an active service or turns on "Use the account that is already there"
- Log in to the control panel and Change password refuse a service that moved here from another client, as its
  subscription is still under that client's customer
- A set up that stopped before the new customer got its owner goes on with the same customer and login

## [1.1.1] - 2026-11-17

- Moved out of GaiaCP into the plugin catalogue: install it under Settings → System → Plugin catalogue. An install that
  had it keeps it, with its settings and data, and updates it from the catalogue from now on. No change to how it
  works.

## [1.1.0] - 2026-11-12

- Change password uses `PUT /v2/logins/{id}/password` (as Blesta's Enhance module), with the older `PATCH /logins/{id}` when Enhance has no such route
- Each website's SSH / SFTP password is set to the client's login password, after create and on Change password (best effort)

## [1.0.1] - 2026-10-26

- Translated into German, Spanish, French, Italian, Dutch, Polish, Brazilian Portuguese and Turkish (machine translated)

## [1.0.0] - 2026-10-25

- Hosting on Enhance over its REST API (`https://<control panel>/api`, access token as Bearer, the server's username = your organisation's ID): each client becomes a customer organisation with an owner login (their email), each hosting service a subscription to a plan with one website for its domain
- Create (customer, login, Owner member, subscription, website; the subscription is removed again when the website fails), suspend and unsuspend (`isSuspended`), change plan, terminate (the subscription's websites, then the subscription; the customer stays), change the client's login password, plans as packages
- Customers and subscriptions made outside GaiaCP are found by the owner's email and the website's domain
- Client area Log in opens Enhance signed in (the owner's SSO link); Servers → Log in opens the login page
- Usage from the subscription's resources (disk space, transfer, mailboxes, databases, websites) when Enhance lists them
- Lists every customer's subscriptions (`ListsAccounts`), for Servers → Compare with the server
- Built from the open-source Enhance modules for WHMCS and Paymenter, since Enhance's API reference could not be reached; not yet tried against a real Enhance server
