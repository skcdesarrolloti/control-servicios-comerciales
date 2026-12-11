# Plantillas de WhatsApp de reportes y cuentas de cobro

Siempre activas. Se crean en Meta en español (`es_CO`) y se prueban cuando queden aprobadas. Los destinatarios se marcan en
**Configuración › Notificaciones internas › Reportes y cuentas de cobro**, por separado para cada tipo de reporte:

- `cuenta_cobro_comercial`: cuenta de cobro creada desde **Mis reportes** (reportes comerciales). El botón abre la cuenta en
  **Reportes › Cuentas de cobro**.
- `cuenta_cobro_avisos`: cuenta de cobro creada desde **Mis reportes de avisos**. El botón abre la cuenta en
  **Reportes de avisos › Cuentas de cobro**.

Quien creó la cuenta no recibe aviso de lo suyo. Los marcados reciben un solo correo (con copias) y cada uno su WhatsApp.

### `scm_cuenta_cobro_creada_funcionario_v1`

Categoría: Utilidad. Botón `Ver cuenta de cobro` (dinámico, URL fija
`https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir={{1}}`). URL de muestra:
`https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?ir=cuentas_cobro_comerciales-41.1767225600.1234.9f2c7a1e5b3d8f6a0c4e2b7d9a1f3c5e7b9d0f2a4c6e8b1d3f5a7c9e0b2d4f6a8`

```text
Hola {{1}}, se registró una cuenta de cobro que requiere tu revisión.

*Tipo:* {{2}}
*Cuenta:* {{3}} por {{4}}
*Incluye:* {{5}} del período {{6}}
*Presentada por:* {{7}}

Revísala en el panel y márcala como pagada cuando se pague.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos:

- `{{1}}` Laura
- `{{2}}` Reportes comerciales (o `Reportes de avisos`)
- `{{3}}` CCO-0041
- `{{4}}` $185.000 (si quedó fuera de plazo: `$185.000 (fuera de plazo)`)
- `{{5}}` 3 reportes
- `{{6}}` 01/12/2026 a 10/12/2026
- `{{7}}` Jocabeth Cantillo · Correo: jocabeth@ejemplo.com · Celular: 3001234567
