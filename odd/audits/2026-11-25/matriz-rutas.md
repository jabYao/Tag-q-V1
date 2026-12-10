# Matriz de rutas — Tag Q

**Commit:** `f6d7f3c` · **Generado:** 2026-11-25 con `php artisan route:list --json`

**Total:** 94 rutas · **Verificación dinámica:** 78 rutas × 4 roles = 312 peticiones (2026-11-25, PostgreSQL, `RefreshDatabase`)

La columna **Verificado** contiene el resultado real por rol de la pasada 4: `G` invitado, `C` cliente, `E` empleado, `A` admin, seguido del código HTTP observado. `—` = ruta de framework sin prueba por rol. `†` = probada con un ID inexistente para no ejecutar la acción; el 404 es del binding tras pasar el middleware. Una ruta no se considera auditada por estar en esta tabla.

## Resumen por clase de acceso

| Clase | Rutas |
|---|---|
| solo admin | 27 |
| admin o empleado | 17 |
| público | 13 |
| autenticado (cualquier rol) | 13 |
| framework · Livewire | 9 |
| solo cliente | 7 |
| framework · solo si APP_ENV != production | 3 |
| webhook · sin sesión | 2 |
| framework · URL firmada | 2 |
| health check | 1 |

## Rutas

| Método | URI | Nombre | Acceso esperado | Middleware | Verificado |
|---|---|---|---|---|---|
| `GET|HEAD` | `/` | `home` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `_dusk/login/{userId}/{guard?}` | `dusk.login` | framework · solo si APP_ENV != production | `—` | — |
| `GET|HEAD` | `_dusk/logout/{guard?}` | `dusk.logout` | framework · solo si APP_ENV != production | `—` | — |
| `GET|HEAD` | `_dusk/user/{guard?}` | `dusk.user` | framework · solo si APP_ENV != production | `—` | — |
| `GET|HEAD` | `admin` | `admin.dashboard` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E200 A200 |
| `GET|HEAD` | `admin/brands` | `admin.brands.index` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `POST` | `admin/brands` | `admin.brands.store` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/brands/create` | `admin.brands.create` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `PUT|PATCH` | `admin/brands/{brand}` | `admin.brands.update` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `DELETE` | `admin/brands/{brand}` | `admin.brands.destroy` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/brands/{brand}/edit` | `admin.brands.edit` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `GET|HEAD` | `admin/clientes` | `admin.customers.index` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `GET|HEAD` | `admin/clientes/{user}` | `admin.customers.show` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `PUT` | `admin/clientes/{user}` | `admin.customers.update` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/clientes/{user}/edit` | `admin.customers.edit` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `PATCH` | `admin/clientes/{user}/toggle-active` | `admin.customers.toggle-active` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C404 E404 A404 † |
| `GET|HEAD` | `admin/collections` | `admin.collections.index` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `POST` | `admin/collections` | `admin.collections.store` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/collections/create` | `admin.collections.create` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `PUT|PATCH` | `admin/collections/{collection}` | `admin.collections.update` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `DELETE` | `admin/collections/{collection}` | `admin.collections.destroy` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/collections/{collection}/edit` | `admin.collections.edit` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `GET|HEAD` | `admin/orders` | `admin.orders.index` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E200 A200 |
| `GET|HEAD` | `admin/orders/{order}` | `admin.orders.show` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E200 A200 |
| `POST` | `admin/orders/{order}/advance` | `admin.orders.advance` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C404 E404 A404 † |
| `PATCH` | `admin/orders/{order}/cancel` | `admin.orders.cancel` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C404 E404 A404 † |
| `POST` | `admin/orders/{order}/refund` | `admin.orders.refund` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C404 E404 A404 † |
| `PATCH` | `admin/orders/{order}/status` | `admin.orders.status` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C404 E404 A404 † |
| `GET|HEAD` | `admin/productos` | `admin.productos.index` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E200 A200 |
| `POST` | `admin/productos` | `admin.productos.store` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/productos/create` | `admin.productos.create` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E403 A200 |
| `PUT|PATCH` | `admin/productos/{product}` | `admin.productos.update` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E302 A302 |
| `DELETE` | `admin/productos/{product}` | `admin.productos.destroy` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/productos/{product}/edit` | `admin.productos.edit` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E200 A200 |
| `GET|HEAD` | `admin/products` | `admin.products.index` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E200 A200 |
| `POST` | `admin/products` | `admin.products.store` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/products/create` | `admin.products.create` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E403 A200 |
| `PUT|PATCH` | `admin/products/{product}` | `admin.products.update` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E302 A302 |
| `DELETE` | `admin/products/{product}` | `admin.products.destroy` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/products/{product}/edit` | `admin.products.edit` | admin o empleado | `Authenticate, EnsureUserHasRole:admin,empleado` | G302 C403 E200 A200 |
| `GET|HEAD` | `admin/users` | `admin.users.index` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `POST` | `admin/users` | `admin.users.store` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/users/create` | `admin.users.create` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `PUT|PATCH` | `admin/users/{user}` | `admin.users.update` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `GET|HEAD` | `admin/users/{user}/edit` | `admin.users.edit` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `GET|HEAD` | `admin/users/{user}/password` | `admin.users.password.edit` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A200 |
| `PUT` | `admin/users/{user}/password` | `admin.users.password.update` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C403 E403 A302 |
| `PATCH` | `admin/users/{user}/toggle-active` | `admin.users.toggle-active` | solo admin | `Authenticate, EnsureUserHasRole:admin` | G302 C404 E404 A404 † |
| `GET|HEAD` | `cambios-y-devoluciones` | `legal.returns` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `carrito` | `cart.index` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `catalogo` | `catalog.index` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `catalogo/{product:slug}` | `catalog.show` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `checkout` | `checkout.index` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `contacto` | `legal.contact` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `envios-y-entregas` | `legal.shipping` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `livewire-cb9522d6/css/{component}.css` | `—` | framework · Livewire | `—` | — |
| `GET|HEAD` | `livewire-cb9522d6/css/{component}.global.css` | `—` | framework · Livewire | `—` | — |
| `GET|HEAD` | `livewire-cb9522d6/js/{component}.js` | `—` | framework · Livewire | `—` | — |
| `GET|HEAD` | `livewire-cb9522d6/livewire.csp.min.js.map` | `—` | framework · Livewire | `—` | — |
| `GET|HEAD` | `livewire-cb9522d6/livewire.js` | `—` | framework · Livewire | `—` | — |
| `GET|HEAD` | `livewire-cb9522d6/livewire.min.js.map` | `—` | framework · Livewire | `—` | — |
| `GET|HEAD` | `livewire-cb9522d6/preview-file/{filename}` | `livewire.preview-file` | framework · Livewire | `—` | — |
| `POST` | `livewire-cb9522d6/update` | `default-livewire.update` | framework · Livewire | `RequireLivewireHeaders` | — |
| `POST` | `livewire-cb9522d6/upload-file` | `livewire.upload-file` | framework · Livewire | `ThrottleRequests:60,1` | — |
| `GET|HEAD` | `login` | `login` | autenticado (cualquier rol) | G200 C302 E302 A302 | G200 C302 E302 A302 |
| `POST` | `logout` | `logout` | autenticado (cualquier rol) | `Authenticate` | G302 C302 E302 A302 |
| `GET|HEAD` | `medios-de-pago` | `legal.payments` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `mi-cuenta` | `customer.account.edit` | solo cliente | `Authenticate, EnsureUserHasRole:cliente` | G302 C200 E403 A403 |
| `GET|HEAD` | `mi-cuenta/contrasena` | `customer.account.password.edit` | solo cliente | `Authenticate, EnsureUserHasRole:cliente` | G302 C200 E403 A403 |
| `PUT` | `mi-cuenta/contrasena` | `customer.account.password.update` | solo cliente | `Authenticate, EnsureUserHasRole:cliente, ThrottleRequests:6,1,password-change-start` | G302 C302 E403 A403 |
| `GET|HEAD` | `mi-cuenta/contrasena/verificar` | `customer.account.password.verify` | solo cliente | `Authenticate, EnsureUserHasRole:cliente` | G302 C302 E403 A403 |
| `POST` | `mi-cuenta/contrasena/verificar` | `customer.account.password.verify.submit` | solo cliente | `Authenticate, EnsureUserHasRole:cliente, ThrottleRequests:10,1,password-change-verify` | G302 C302 E403 A403 |
| `POST` | `mi-cuenta/contrasena/verificar/reenviar` | `customer.account.password.verify.resend` | solo cliente | `Authenticate, EnsureUserHasRole:cliente, ThrottleRequests:6,1,password-change-resend` | G302 C302 E403 A403 |
| `PUT` | `mi-cuenta/datos` | `customer.account.update` | solo cliente | `Authenticate, EnsureUserHasRole:cliente` | G302 C302 E403 A403 |
| `GET|HEAD` | `mis-pedidos` | `customer.orders.index` | autenticado (cualquier rol) | `Authenticate` | G302 C200 E200 A200 |
| `GET|HEAD` | `mis-pedidos/{order}` | `customer.orders.show` | autenticado (cualquier rol) | `Authenticate` | G302 C200 E404 A404 |
| `GET|HEAD` | `pedido/{order:code}/{token}` | `orders.public.show` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `politica-de-cookies` | `legal.cookies` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `politica-de-privacidad` | `legal.privacy` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `recuperar-contrasena` | `password.request` | autenticado (cualquier rol) | `RedirectIfAuthenticated` | G200 C302 E302 A302 |
| `POST` | `recuperar-contrasena` | `password.email` | autenticado (cualquier rol) | `RedirectIfAuthenticated, ThrottleRequests:6,1` | G302 C302 E302 A302 |
| `GET|HEAD` | `register` | `register` | autenticado (cualquier rol) | G200 C302 E302 A302 | G200 C302 E302 A302 |
| `POST` | `register` | `register.store` | autenticado (cualquier rol) | `RedirectIfAuthenticated` | G302 C302 E302 A302 |
| `POST` | `register/resend` | `register.resend` | autenticado (cualquier rol) | `RedirectIfAuthenticated` | G302 C302 E302 A302 |
| `GET|HEAD` | `register/verify` | `register.verify` | autenticado (cualquier rol) | `RedirectIfAuthenticated` | G302 C302 E302 A302 |
| `POST` | `register/verify` | `register.verify.submit` | autenticado (cualquier rol) | `RedirectIfAuthenticated` | G302 C302 E302 A302 |
| `POST` | `resend/webhook` | `resend.webhook` | webhook · sin sesión | `—` | G400 C400 E400 A400 |
| `POST` | `restablecer-contrasena` | `password.store` | autenticado (cualquier rol) | `RedirectIfAuthenticated, ThrottleRequests:6,1` | G302 C302 E302 A302 |
| `GET|HEAD` | `restablecer-contrasena/{token}` | `password.reset` | autenticado (cualquier rol) | `RedirectIfAuthenticated` | G200 C302 E302 A302 |
| `GET|HEAD` | `storage/{path}` | `storage.local` | framework · URL firmada | `—` | G403 C403 E403 A403 |
| `PUT` | `storage/{path}` | `storage.local.upload` | framework · URL firmada | `—` | G403 C403 E403 A403 |
| `GET|HEAD` | `terminos-y-condiciones` | `legal.terms` | público | `—` | G200 C200 E200 A200 |
| `GET|HEAD` | `up` | `—` | health check | `—` | G200 C200 E200 A200 |
| `POST` | `webhooks/wompi` | `webhooks.wompi` | webhook · sin sesión | `—` | G401 C401 E401 A401 |
