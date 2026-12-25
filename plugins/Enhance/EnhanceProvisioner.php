<?php

namespace Plugins\Enhance;

use App\Enums\ServiceStatus;
use App\Models\Client;
use App\Models\Server;
use App\Models\Service;
use App\Provisioning\AccountState;
use App\Provisioning\AccountUsage;
use App\Provisioning\HostingProvisioner;
use App\Provisioning\ListsAccounts;
use App\Provisioning\PanelAccount;
use App\Provisioning\ProvisioningException;
use App\Support\DomainName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Enhance: each GaiaCP client is a customer organisation under the server's own organisation (the server's username),
 * owned by a login with the client's email; each hosting service is a subscription of that customer to a plan (the
 * service's package = the plan's name) with one website for the service's domain. Enhance knows these by ids, kept in
 * `enhance_customers` (client + server → organisation) and `enhance_accounts` (service → subscription and website).
 *
 * A client's email address doesn't prove that an Enhance customer or login with that email is theirs, and the login
 * opens every site of its customer. So a new service only goes under a customer GaiaCP made for the client; when the
 * email is already used in Enhance, the set up stops. A site made elsewhere is found by its owner's email and its
 * domain together, and becomes the client's (with its customer) once an admin says so: the service is active, or is
 * linked with "Use the account that is already there".
 *
 * The client's Enhance login is one for all their services on the server: its password is the first service's, and
 * Change password changes it for all of them (their stored passwords too).
 */
class EnhanceProvisioner implements HostingProvisioner, ListsAccounts
{
    /** @var array<string, string>|null plan id => name */
    private ?array $plans = null;

    public function __construct(
        private EnhanceClient $api,
        private Server $server,
    ) {}

    public function testConnection(): string
    {
        $org = $this->api->get('/orgs/'.$this->masterOrg());

        return sprintf('Enhance, %s, %d plan(s)', is_array($org) && filled($org['name'] ?? null) ? $org['name'] : $this->masterOrg(), count($this->plans()));
    }

    public function packages(): array
    {
        return array_values(array_unique(array_values($this->plans())));
    }

    public function accountState(Service $service): AccountState
    {
        $account = $this->account($service);
        $subscription = $account ? $this->subscription($account) : null;

        return match (true) {
            $subscription === null => AccountState::Missing,
            self::isSuspended($subscription) => AccountState::Suspended,
            default => AccountState::Active,
        };
    }

    public function accountDomain(Service $service): ?string
    {
        $account = $this->account($service);

        if ($account === null || $this->subscription($account) === null) {
            return null;
        }

        $domain = $this->subscriptionWebsites($account)[0]['domain'] ?? null;

        return $service->domain && $domain === DomainName::toAscii($service->domain) ? $service->domain : $domain;
    }

    public function createAccount(Service $service, string $password): void
    {
        if (! $service->domain || ! $service->package) {
            throw new ProvisioningException('An Enhance subscription needs a domain and a plan.');
        }

        $planId = $this->planId($service->package);
        $orgId = $this->customerOrg($service, $password);

        $subscription = $this->api->post("/orgs/{$this->masterOrg()}/customers/{$orgId}/subscriptions", ['planId' => is_numeric($planId) ? (int) $planId : $planId]);
        $subscriptionId = self::id($subscription)
            ?? throw new ProvisioningException('Enhance created the subscription but did not return its id.');

        try {
            $website = $this->api->post("/orgs/{$orgId}/websites", [
                'domain' => DomainName::toAscii($service->domain),
                'subscriptionId' => is_numeric($subscriptionId) ? (int) $subscriptionId : $subscriptionId,
            ], timeout: 180);
        } catch (ProvisioningException $e) {
            // No half-made account: the next try starts again.
            rescue(fn () => $this->api->delete("/orgs/{$orgId}/subscriptions/{$subscriptionId}", ['force' => 'true']), report: false);

            throw $e;
        }

        $this->remember($service, $orgId, $subscriptionId, self::id($website));

        if (filled(self::id($website))) {
            // A client sharing a customer took its login's password (customerOrg()).
            $this->setSshPassword($orgId, (string) self::id($website), (string) ($service->password ?: $password));
        }
    }

    /**
     * The website's SSH / SFTP password, the same as the login's (as Blesta's Enhance module does). Best effort: the
     * website works without it and a refusal is only in the module log.
     */
    private function setSshPassword(string $orgId, string $websiteId, string $password): void
    {
        rescue(fn () => $this->api->post("/orgs/{$orgId}/websites/{$websiteId}/ssh/password", ['newPassword' => $password], secrets: [$password]), report: false);
    }

    /** Enhance's own suspension of the subscription; its reason stays in GaiaCP. */
    public function suspendAccount(Service $service, string $reason): void
    {
        $account = $this->existing($service);
        $this->api->patch("/orgs/{$account->org_id}/subscriptions/{$account->subscription_id}", ['isSuspended' => true]);
    }

    public function unsuspendAccount(Service $service): void
    {
        $account = $this->existing($service);
        $this->api->patch("/orgs/{$account->org_id}/subscriptions/{$account->subscription_id}", ['isSuspended' => false]);
    }

    /** Deletes the subscription's websites (and their files), then the subscription. The customer stays. */
    public function terminateAccount(Service $service): void
    {
        $account = $this->existing($service);

        foreach ($this->subscriptionWebsites($account) as $website) {
            $this->api->delete("/orgs/{$account->org_id}/websites/{$website['id']}");
        }

        $this->api->delete("/orgs/{$account->org_id}/subscriptions/{$account->subscription_id}", ['force' => 'true']);
        DB::table('enhance_accounts')->where('service_id', $service->id)->delete();
    }

    public function changePackage(Service $service, string $package): void
    {
        $account = $this->existing($service);
        $planId = $this->planId($package);

        $this->api->patch("/orgs/{$account->org_id}/subscriptions/{$account->subscription_id}", ['planId' => is_numeric($planId) ? (int) $planId : $planId]);
    }

    /**
     * The password of the client's Enhance login (the customer's owner), shared by all their services on this server,
     * so those keep the same stored password.
     */
    public function changePassword(Service $service, string $password): void
    {
        $account = $this->ownCustomers($service);
        $loginId = $this->owner($account->org_id)['loginId'] ?? null;

        if (blank($loginId)) {
            throw new ProvisioningException('Enhance did not say which login owns this customer.');
        }

        // As Blesta's Enhance module; an Enhance without that route takes the older PATCH.
        if (! $this->api->put("/v2/logins/{$loginId}/password", ['newPassword' => $password], secrets: [$password])) {
            $this->api->patch("/logins/{$loginId}", ['password' => $password], secrets: [$password]);
        }

        foreach ($this->websites($account->org_id) as $website) {
            $this->setSshPassword($account->org_id, $website['id'], $password);
        }

        $this->siblings($service, $account->org_id)->each(fn (Service $other) => $other->update(['password' => $password]));
    }

    /** A one-time sign-in link for the customer's owner (Enhance's SSO). */
    public function loginUrl(Service $service, string $clientIp): string
    {
        $account = $this->ownCustomers($service);
        $memberId = $this->owner($account->org_id)['id'] ?? null;

        if (blank($memberId)) {
            throw new ProvisioningException('Enhance did not say which login owns this customer.');
        }

        $reply = $this->api->get("/orgs/{$account->org_id}/members/{$memberId}/sso");
        $url = is_string($reply) ? $reply : ($reply['url'] ?? $reply['loginUrl'] ?? null);

        if (! is_string($url) || ! str_starts_with(trim($url, " \"\n"), 'http')) {
            throw new ProvisioningException('Enhance did not return a sign-in link.');
        }

        return trim($url, " \"\n");
    }

    /** The control panel's login page. */
    public function adminLoginUrl(string $clientIp): string
    {
        return $this->api->baseUrl().'/';
    }

    /**
     * The subscription's resources as Enhance lists them (`resources`: name, usage, total; bytes for disk and
     * transfer). Read leniently: what isn't there stays unknown.
     */
    public function usage(Service $service): AccountUsage
    {
        $account = $this->existing($service);
        $subscription = $this->subscription($account)
            ?? throw new ProvisioningException("There is no Enhance subscription for {$service->label} on {$this->server->name}.");

        $resources = [];
        foreach ((array) ($subscription['resources'] ?? []) as $key => $resource) {
            if (is_array($resource)) {
                $name = strtolower((string) ($resource['name'] ?? $resource['type'] ?? $key));
                $resources[$name] = [self::number($resource['usage'] ?? $resource['used'] ?? null), self::number($resource['total'] ?? $resource['limit'] ?? null)];
            }
        }

        $pick = fn (string ...$names) => collect($names)->map(fn (string $name) => $resources[strtolower($name)] ?? null)->first(fn ($value) => $value !== null);

        $counts = [];
        foreach (['email_accounts' => ['mailboxes', 'emails'], 'databases' => ['mysqlDbs', 'databases'], 'sites' => ['websites']] as $key => $names) {
            if ($value = $pick(...$names)) {
                $counts[$key] = $value;
            }
        }

        $disk = $pick('diskSpace', 'disk', 'storage') ?? [null, null];
        $transfer = $pick('transfer', 'bandwidth') ?? [null, null];

        return new AccountUsage($disk[0], $disk[1] ?: null, $transfer[0], $transfer[1] ?: null, $counts);
    }

    /** Every customer's subscriptions, named by the GaiaCP service when known, else by the website's domain. */
    public function accounts(): array
    {
        $known = DB::table('enhance_accounts')
            ->join('services', 'services.id', '=', 'enhance_accounts.service_id')
            ->where('enhance_accounts.server_id', $this->server->id)
            ->pluck('services.username', 'enhance_accounts.subscription_id');

        $accounts = [];
        foreach ($this->items($this->api->get("/orgs/{$this->masterOrg()}/customers", ['limit' => 500], timeout: 60)) as $customer) {
            $orgId = (string) ($customer['id'] ?? '');

            if ($orgId === '') {
                continue;
            }

            $websites = $this->websites($orgId);

            foreach ($this->items($this->api->get("/orgs/{$this->masterOrg()}/customers/{$orgId}/subscriptions", ['limit' => 250])) as $subscription) {
                $id = (string) self::id($subscription);
                $domain = collect($websites)->firstWhere('subscription_id', $id)['domain'] ?? null;
                $planId = (string) ($subscription['planId'] ?? $subscription['plan']['id'] ?? '');

                $accounts[] = new PanelAccount(
                    username: filled($known[$id] ?? null) ? $known[$id] : ($domain ?? "subscription-{$id}"),
                    domain: $domain,
                    package: $this->plans()[$planId] ?? ($subscription['planName'] ?? $subscription['plan']['name'] ?? null),
                    suspended: self::isSuspended($subscription),
                );
            }
        }

        return $accounts;
    }

    /**
     * The service's subscription on this server: remembered, else found by its domain under the client's customer, or
     * under one whose owner has the client's email (kept as theirs only once the service is no longer pending).
     */
    private function account(Service $service): ?object
    {
        $account = DB::table('enhance_accounts')->where('service_id', $service->id)->where('server_id', $this->server->id)->first();

        if ($account !== null || ! $service->domain) {
            return $account;
        }

        $own = $this->customer($service->client)?->org_id;
        $orgId = $own ?? $this->customerWithEmail($service->client);
        $domain = DomainName::toAscii($service->domain);
        $website = $orgId ? collect($this->websites($orgId))->first(fn (array $w) => strcasecmp((string) $w['domain'], $domain) === 0 && $w['subscription_id'] !== null) : null;

        if ($website === null) {
            return null;
        }

        if ($own === null && $service->status === ServiceStatus::Pending) {
            return (object) ['org_id' => $orgId, 'subscription_id' => $website['subscription_id'], 'website_id' => $website['id']];
        }

        if ($own === null) {
            $this->rememberCustomer($service->client, $orgId);
        }

        $this->remember($service, $orgId, $website['subscription_id'], $website['id']);

        return DB::table('enhance_accounts')->where('service_id', $service->id)->first();
    }

    private function existing(Service $service): object
    {
        return $this->account($service)
            ?? throw new ProvisioningException("There is no Enhance subscription for {$service->label} on {$this->server->name}.");
    }

    /**
     * The same, for what opens or changes the login of its customer, which has all their sites: refused for a service
     * that moved here from another client, as its subscription is still under that client's customer.
     */
    private function ownCustomers(Service $service): object
    {
        $account = $this->existing($service);
        $clients = DB::table('enhance_customers')->where('server_id', $this->server->id)->where('org_id', $account->org_id)->pluck('client_id');

        if ($clients->isNotEmpty() && ! $clients->contains($service->client_id)) {
            throw new ProvisioningException("The subscription of {$service->label} belongs to the Enhance customer of another client, whose login opens all their sites. GaiaCP doesn't open or change that login for this client.");
        }

        return $account;
    }

    /** @return array<string, mixed>|null the subscription, or null when Enhance no longer has it */
    private function subscription(object $account): ?array
    {
        $subscription = $this->api->find("/orgs/{$account->org_id}/subscriptions/{$account->subscription_id}");

        return is_array($subscription) ? $subscription : null;
    }

    /**
     * The client's customer organisation, created (with its owner login: the client's email and $password) when
     * there is none. A client who already shares a customer with other services takes their password.
     */
    private function customerOrg(Service $service, string $password): string
    {
        $client = $service->client;
        $customer = $this->customer($client) ?? $this->customerOfOtherServices($service);

        if ($customer) {
            if ($other = $this->siblings($service, $customer->org_id)->first(fn (Service $s) => filled($s->password))) {
                $service->update(['password' => $other->password]);
            }

            $this->makeOwner($customer);

            return $customer->org_id;
        }

        if ($this->customerWithEmail($client) || $this->loginExists($client)) {
            throw new ProvisioningException("Enhance already has a login with the email {$client->email}, which GaiaCP did not make for this client, so nothing was created. If it is theirs, first add a site they already have there to this client in GaiaCP, as an active service on {$this->server->name} with its domain. If nothing uses that login, delete it in Enhance and try again.");
        }

        $name = $client->company ?: $client->name;
        $orgId = self::id($this->api->post("/orgs/{$this->masterOrg()}/customers", ['name' => $name]))
            ?? throw new ProvisioningException('Enhance created the customer but did not return its id.');

        try {
            $loginId = self::id($this->api->post('/logins', ['email' => $client->email, 'name' => $client->name, 'password' => $password], ['orgId' => $orgId], secrets: [$password]))
                ?? throw new ProvisioningException('Enhance created the login but did not return its id.');
        } catch (ProvisioningException $e) {
            rescue(fn () => $this->api->delete("/orgs/{$orgId}"), report: false);

            throw $e;
        }

        $this->makeOwner($this->rememberCustomer($client, $orgId, $loginId));

        return $orgId;
    }

    /** Makes the login of a new customer its owner; nothing to do once it is. */
    private function makeOwner(object $customer): void
    {
        if ($customer->pending_login_id === null) {
            return;
        }

        $this->api->post("/orgs/{$customer->org_id}/members", ['loginId' => $customer->pending_login_id, 'roles' => ['Owner']]);
        DB::table('enhance_customers')->where('id', $customer->id)->update(['pending_login_id' => null, 'updated_at' => now()]);
    }

    /** Whether Enhance already has a login with the client's email, also outside this organisation's customers. */
    private function loginExists(Client $client): bool
    {
        return collect($this->items(rescue(fn () => $this->api->get('/logins', ['limit' => 500]), [], report: false)))
            ->contains(fn (array $login) => strcasecmp((string) ($login['email'] ?? ''), (string) $client->email) === 0);
    }

    /** The customer GaiaCP keeps for the client on this server. */
    private function customer(Client $client): ?object
    {
        return DB::table('enhance_customers')->where('server_id', $this->server->id)->where('client_id', $client->id)->first();
    }

    /** The client's customer through a site of theirs made elsewhere that an admin added here and was not looked up yet. */
    private function customerOfOtherServices(Service $service): ?object
    {
        Service::query()
            ->where('client_id', $service->client_id)->where('server_id', $this->server->id)->whereKeyNot($service->id)
            ->whereIn('status', [ServiceStatus::Active, ServiceStatus::Suspended])
            ->get()
            ->each(fn (Service $other) => $this->account($other));

        return $this->customer($service->client);
    }

    /** The id of a customer in Enhance whose owner has the client's email. */
    private function customerWithEmail(Client $client): ?string
    {
        $customer = collect($this->items($this->api->get("/orgs/{$this->masterOrg()}/customers", ['limit' => 500], timeout: 60)))
            ->first(fn (array $customer) => strcasecmp((string) ($customer['ownerEmail'] ?? ''), (string) $client->email) === 0);

        return self::id($customer);
    }

    private function rememberCustomer(Client $client, string $orgId, ?string $pendingLoginId = null): object
    {
        DB::table('enhance_customers')->insert([
            'server_id' => $this->server->id, 'client_id' => $client->id, 'org_id' => $orgId, 'pending_login_id' => $pendingLoginId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->customer($client);
    }

    /** @return array<string, mixed> the customer's owner (an active member with the Owner role) */
    private function owner(string $orgId): array
    {
        return collect($this->items($this->api->get("/orgs/{$orgId}/members", ['limit' => 250])))
            ->sortByDesc(fn (array $member) => (bool) ($member['isActive'] ?? true))
            ->first(fn (array $member) => in_array('Owner', (array) ($member['roles'] ?? []), true)) ?? [];
    }

    /**
     * The customer's websites (of one subscription), as id, domain and subscription_id.
     *
     * @return list<array{id: string, domain: ?string, subscription_id: ?string}>
     */
    private function websites(string $orgId, ?string $subscriptionId = null): array
    {
        $query = ['limit' => 500] + ($subscriptionId !== null ? ['subscriptionId' => $subscriptionId] : []);

        return collect($this->items($this->api->get("/orgs/{$orgId}/websites", $query)))
            ->map(fn (array $website) => [
                'id' => (string) self::id($website),
                'domain' => ($domain = $website['domain']['domain'] ?? $website['domain'] ?? null) && is_string($domain) ? strtolower($domain) : null,
                'subscription_id' => isset($website['subscriptionId']) ? (string) $website['subscriptionId'] : null,
            ])
            ->filter(fn (array $website) => $website['id'] !== '' && ($subscriptionId === null || $website['subscription_id'] === $subscriptionId))
            ->values()
            ->all();
    }

    /**
     * The subscription's websites; the remembered one when Enhance's list doesn't say which subscription each is on.
     *
     * @return list<array{id: string, domain: ?string, subscription_id: ?string}>
     */
    private function subscriptionWebsites(object $account): array
    {
        $websites = $this->websites($account->org_id, $account->subscription_id);

        if ($websites === [] && $account->website_id) {
            $website = $this->api->find("/orgs/{$account->org_id}/websites/{$account->website_id}");
            $domain = is_array($website) ? ($website['domain']['domain'] ?? $website['domain'] ?? null) : null;
            $websites = is_array($website) ? [['id' => (string) $account->website_id, 'domain' => is_string($domain) ? strtolower($domain) : null, 'subscription_id' => (string) $account->subscription_id]] : [];
        }

        return $websites;
    }

    /** @return array<string, string> plan id => name */
    private function plans(): array
    {
        return $this->plans ??= collect($this->items($this->api->get("/orgs/{$this->masterOrg()}/plans", timeout: 15)))
            ->filter(fn (array $plan) => filled($plan['id'] ?? null) && filled($plan['name'] ?? null))
            ->mapWithKeys(fn (array $plan) => [(string) $plan['id'] => (string) $plan['name']])
            ->all();
    }

    private function planId(string $name): string
    {
        $id = array_search($name, $this->plans(), true);

        return $id === false
            ? throw new ProvisioningException("Enhance has no plan named {$name} on {$this->server->name}.")
            : (string) $id;
    }

    /** @return Collection<int, Service> the client's other services with a subscription under the same customer here */
    private function siblings(Service $service, string $orgId): Collection
    {
        $ids = DB::table('enhance_accounts')->where('server_id', $this->server->id)->where('org_id', $orgId)->where('service_id', '!=', $service->id)->pluck('service_id');

        return Service::query()->whereKey($ids)->get();
    }

    private function remember(Service $service, string $orgId, string $subscriptionId, ?string $websiteId): void
    {
        DB::table('enhance_accounts')->updateOrInsert(
            ['service_id' => $service->id],
            ['server_id' => $this->server->id, 'org_id' => $orgId, 'subscription_id' => $subscriptionId, 'website_id' => $websiteId, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function masterOrg(): string
    {
        return (string) $this->server->username
            ?: throw new ProvisioningException('The Enhance server needs its organisation ID as the username.');
    }

    /**
     * @param  array<mixed>|string|null  $reply
     * @return list<array<string, mixed>>
     */
    private function items(array|string|null $reply): array
    {
        $items = is_array($reply) ? ($reply['items'] ?? (array_is_list($reply) ? $reply : [])) : [];

        return array_values(array_filter((array) $items, 'is_array'));
    }

    /** @param  array<mixed>|string|null  $reply */
    private static function id(array|string|null $reply): ?string
    {
        $id = is_array($reply) ? ($reply['id'] ?? null) : null;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /** @param  array<string, mixed>  $subscription */
    private static function isSuspended(array $subscription): bool
    {
        return (bool) ($subscription['isSuspended'] ?? $subscription['suspended'] ?? false)
            || filled($subscription['suspendedBy'] ?? null)
            || strtolower((string) ($subscription['status'] ?? '')) === 'suspended';
    }

    private static function number(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
