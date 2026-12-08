import { Eraser } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { Button } from '../ui'

/**
 * Quadro para desenhar a assinatura com o dedo ou o mouse. Só gera a imagem (PNG);
 * quem confere se tem traço e guarda é o servidor (1.14, R10).
 */
export function SignaturePad({ onChange }: { onChange: (dataUrl: string | null) => void }) {
  const canvas = useRef<HTMLCanvasElement>(null)
  const drawing = useRef(false)
  const last = useRef<{ x: number; y: number } | null>(null)
  const [empty, setEmpty] = useState(true)

  useEffect(() => {
    const c = canvas.current
    if (!c) return
    // Resolução real da tela, para o traço não ficar serrilhado.
    const ratio = Math.min(window.devicePixelRatio || 1, 2)
    c.width = c.clientWidth * ratio
    c.height = c.clientHeight * ratio
    const ctx = c.getContext('2d')
    if (ctx) { ctx.scale(ratio, ratio); ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.lineWidth = 2.6; ctx.strokeStyle = '#1c1917' }
  }, [])

  const point = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const r = e.currentTarget.getBoundingClientRect()
    return { x: e.clientX - r.left, y: e.clientY - r.top }
  }
  const down = (e: React.PointerEvent<HTMLCanvasElement>) => {
    e.currentTarget.setPointerCapture(e.pointerId)
    drawing.current = true
    last.current = point(e)
  }
  const move = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const ctx = canvas.current?.getContext('2d')
    if (!drawing.current || !ctx || !last.current) return
    const p = point(e)
    ctx.beginPath(); ctx.moveTo(last.current.x, last.current.y); ctx.lineTo(p.x, p.y); ctx.stroke()
    last.current = p
    if (empty) setEmpty(false)
  }
  const up = () => {
    if (!drawing.current) return
    drawing.current = false
    last.current = null
    if (!empty && canvas.current) onChange(canvas.current.toDataURL('image/png'))
  }
  const clear = () => {
    const c = canvas.current
    c?.getContext('2d')?.clearRect(0, 0, c.width, c.height)
    setEmpty(true)
    onChange(null)
  }

  return (
    <div className="flex flex-col gap-2">
      <div className="relative rounded-2xl border-2 border-dashed border-line bg-white">
        <canvas ref={canvas} aria-label="Quadro para desenhar a assinatura" role="img"
          className="block h-44 w-full touch-none cursor-crosshair rounded-2xl"
          onPointerDown={down} onPointerMove={move} onPointerUp={up} onPointerCancel={up} onPointerLeave={up} />
        {empty && <p className="pointer-events-none absolute inset-0 grid place-items-center text-sm text-stone-400">Assine aqui com o dedo</p>}
        <div className="pointer-events-none absolute inset-x-6 bottom-8 border-b border-stone-300" aria-hidden />
      </div>
      <div className="flex justify-end">
        <Button variant="ghost" size="sm" icon={<Eraser className="size-4" aria-hidden />} onClick={clear} disabled={empty}>Limpar</Button>
      </div>
    </div>
  )
}
