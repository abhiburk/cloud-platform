import { describe, expect, it } from 'vitest'

import { nextTierAddress } from '../compute'

describe('nextTierAddress', () => {
  it('offers the first /24 of the VPC no tier uses, as gateway .1 and netmask', () => {
    expect(nextTierAddress('10.10.0.0/16', [])).toEqual({ gateway: '10.10.0.1', netmask: '255.255.255.0' })
    expect(nextTierAddress('10.10.0.0/16', ['10.10.0.0/24', '10.10.1.0/24'])).toEqual({ gateway: '10.10.2.1', netmask: '255.255.255.0' })
    expect(nextTierAddress('10.10.0.0/16', ['10.10.0.0/23'])).toEqual({ gateway: '10.10.2.1', netmask: '255.255.255.0' })   // a /23 takes two
    expect(nextTierAddress('10.10.5.0/24', ['10.10.5.0/24'])).toBeNull()
  })
})
